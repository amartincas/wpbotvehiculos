<?php

namespace App\Services\Workshop;

use App\Models\Contact;
use App\Models\Store;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Models\WorkOrderItem;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Consultas de un taller: SOLO sobre las órdenes que él registró. Un
 * vehículo o cliente "es del taller" si el taller tiene órdenes suyas; las
 * órdenes de otros talleres nunca se incluyen.
 */
class WorkshopQueryService
{
    public const DEFAULT_LIMIT = 5;
    public const MAX_LIMIT = 20;
    public const MAX_RANGE_DAYS = 366;
    public const BASIS_SERVICE = 'service_date';
    public const BASIS_CREATED = 'created_at';

    public function orders(Store $store): Builder
    {
        return WorkOrder::withoutGlobalScope('store')
            ->where('store_id', $store->id)
            ->with(['vehicle', 'items'])
            ->orderByDesc('service_date')
            ->orderByDesc('id');
    }

    /** @throws WorkOrderException si no es del taller */
    public function order(Store $store, int $orderId): WorkOrder
    {
        return $this->orders($store)->whereKey($orderId)->first()
            ?? throw new WorkOrderException('not_found', 'Orden no encontrada.');
    }

    /**
     * Órdenes ABIERTAS del taller para una placa, más antiguas primero. Quien
     * llama nunca elige una sola por su cuenta: con varias exige selección explícita.
     */
    public function openOrders(Store $store, string $plate): Collection
    {
        return WorkOrder::withoutGlobalScope('store')
            ->where('store_id', $store->id)
            ->open()
            ->whereHas('vehicle', fn ($q) => $q->where('plate', Vehicle::normalizePlate($plate)))
            ->with(['vehicle', 'items', 'createdByManager'])
            ->orderBy('id')
            ->get();
    }

    /** Órdenes propias de un vehículo (por placa). */
    public function vehicleHistory(Store $store, string $plate): Collection
    {
        return $this->orders($store)
            ->whereHas('vehicle', fn ($q) => $q->where('plate', Vehicle::normalizePlate($plate)))
            ->get();
    }

    /**
     * Búsqueda de órdenes del taller con filtros combinables (todos se
     * aplican a la vez) y totales calculados sobre TODAS las coincidencias,
     * antes de paginar. Parte siempre de orders($store): ningún filtro sale
     * del taller.
     *
     * Fechas: Y-m-d en la zona horaria del taller, rango inclusivo.
     * date_basis service_date = atendidas (por defecto); created_at =
     * registradas en el sistema.
     *
     * @return array{orders: Collection, count: int, total_sum: ?float, total_is_partial: bool, orders_without_cost: int, orders_with_partial_cost: int, has_more: bool, next_offset: ?int, offset: int, limit: int, filters: array, last_mileage: ?array}
     *
     * @throws WorkOrderException
     */
    public function search(Store $store, array $criteria): array
    {
        $limit = min(self::MAX_LIMIT, max(1, (int) ($criteria['limit'] ?? self::DEFAULT_LIMIT)));
        $offset = $this->offset($criteria['offset'] ?? null);
        $query = $this->orders($store);
        $filters = [];

        if (filled($criteria['order_id'] ?? null)) {
            $id = filter_var($criteria['order_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($id === false) {
                throw new WorkOrderException('invalid_filters', 'order_id debe ser un número de orden válido.');
            }
            $query->whereKey($id);
            $filters['order_id'] = $id;
        }

        $plate = null;
        if (filled($criteria['plate'] ?? null)) {
            $plate = Vehicle::normalizePlate((string) $criteria['plate']);

            if ($plate === '') {
                throw new WorkOrderException('invalid_filters', 'La placa no es válida.');
            }
            $query->whereHas('vehicle', fn ($q) => $q->where('plate', $plate));
            $filters['plate'] = $plate;
        }

        if (filled($criteria['status'] ?? null)) {
            if (!array_key_exists($criteria['status'], WorkOrder::STATUSES)) {
                throw new WorkOrderException('invalid_filters', 'status debe ser open o finalized.');
            }
            $query->where('status', $criteria['status']);
            $filters['status'] = $criteria['status'];
        }

        if (filled($criteria['customer'] ?? null)) {
            $filters['customer'] = $this->filterCustomer($query, (string) $criteria['customer']);
        }

        if ($range = $this->dateRange($store, $criteria)) {
            $this->filterDates($query, $store, ...$range);
            $filters += ['date_basis' => $range[2], 'date_from' => $range[0]->format('Y-m-d'), 'date_to' => $range[1]->format('Y-m-d')];
        }

        // Totales sobre todas las coincidencias (sin orden ni paginación).
        $all = fn () => (clone $query)->reorder();
        $ids = $all()->select('work_orders.id');
        $knownCosts = WorkOrderItem::query()->whereIn('work_order_id', $ids)->whereNotNull('cost');
        $count = $all()->count();
        $withoutCost = $all()->whereDoesntHave('items', fn ($q) => $q->whereNotNull('cost'))->count();
        $partialCost = $all()
            ->whereHas('items', fn ($q) => $q->whereNull('cost'))
            ->whereHas('items', fn ($q) => $q->whereNotNull('cost'))
            ->count();

        $orders = (clone $query)->offset($offset)->limit($limit)->get();
        $hasMore = $offset + $orders->count() < $count;

        return [
            'orders' => $orders,
            'count' => $count,
            'total_sum' => (clone $knownCosts)->exists() ? round((float) $knownCosts->sum('cost'), 2) : null,
            'total_is_partial' => $withoutCost > 0 || $partialCost > 0,
            'orders_without_cost' => $withoutCost,
            'orders_with_partial_cost' => $partialCost,
            'has_more' => $hasMore,
            'next_offset' => $hasMore ? $offset + $orders->count() : null,
            'offset' => $offset,
            'limit' => $limit,
            'filters' => $filters,
            'last_mileage' => $plate !== null ? $this->lastMileage($store, $plate) : null,
        ];
    }

    public function vehicles(Store $store): Builder
    {
        return Vehicle::query()
            ->whereHas('workOrders', fn ($q) => $q->withoutGlobalScope('store')->where('store_id', $store->id))
            ->withCount(['workOrders as store_orders_count' => fn ($q) => $q->withoutGlobalScope('store')->where('store_id', $store->id)])
            ->orderBy('plate');
    }

    public function customers(Store $store): Builder
    {
        return Contact::query()
            ->whereHas('workOrders', fn ($q) => $q->withoutGlobalScope('store')->where('store_id', $store->id))
            ->withCount(['workOrders as store_orders_count' => fn ($q) => $q->withoutGlobalScope('store')->where('store_id', $store->id)])
            ->orderBy('phone');
    }

    /** @throws WorkOrderException */
    private function offset(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        $offset = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if ($offset === false) {
            throw new WorkOrderException('invalid_filters', 'offset debe ser un entero mayor o igual a 0.');
        }

        return $offset;
    }

    /**
     * Teléfono (solo dígitos, mínimo 7). Con 10 o más dígitos: igual o
     * terminado en ellos, para aceptarlo con o sin código de país. Con 7 a 9:
     * solo coincidencia exacta (una terminación corta mezclaría clientes).
     * Si no es teléfono, nombre (mínimo 3 caracteres), coincidencia parcial.
     *
     * @throws WorkOrderException
     */
    private function filterCustomer(Builder $query, string $customer): array
    {
        $value = trim($customer);
        $digits = Phone::normalize($value);

        if (!preg_match('/\p{L}/u', $value) && strlen($digits) >= 7) {
            strlen($digits) >= 10
                ? $query->where(fn ($q) => $q->where('customer_phone', $digits)->orWhere('customer_phone', 'like', "%{$digits}"))
                : $query->where('customer_phone', $digits);

            return ['phone' => $digits];
        }

        $name = trim(str_replace(['%', '_'], '', $value));

        if (mb_strlen($name) < 3 || !preg_match('/\p{L}/u', $name)) {
            throw new WorkOrderException('invalid_filters', 'customer debe ser un nombre (mínimo 3 letras) o un teléfono (mínimo 7 dígitos).');
        }

        $query->where('customer_name', 'like', "%{$name}%");

        return ['name' => $name];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string}|null
     *
     * @throws WorkOrderException
     */
    private function dateRange(Store $store, array $criteria): ?array
    {
        $from = $criteria['date_from'] ?? null;
        $to = $criteria['date_to'] ?? null;
        $basis = filled($criteria['date_basis'] ?? null) ? (string) $criteria['date_basis'] : self::BASIS_SERVICE;

        if (!in_array($basis, [self::BASIS_SERVICE, self::BASIS_CREATED], true)) {
            throw new WorkOrderException('invalid_filters', 'date_basis debe ser service_date (atendidas) o created_at (registradas).');
        }

        if (blank($from) && blank($to)) {
            return null;
        }

        if (blank($from)) {
            throw new WorkOrderException('invalid_filters', 'Indica date_from (date_to solo no basta).');
        }

        $tz = $store->localTimezone();
        $fromDate = $this->localDate($from, $tz, 'date_from');
        $toDate = filled($to) ? $this->localDate($to, $tz, 'date_to') : CarbonImmutable::now($tz)->startOfDay();

        if ($toDate->lt($fromDate)) {
            throw new WorkOrderException('invalid_filters', 'date_to no puede ser anterior a date_from.');
        }

        if ($fromDate->diffInDays($toDate) + 1 > self::MAX_RANGE_DAYS) {
            throw new WorkOrderException('range_too_wide', 'El periodo máximo es de ' . self::MAX_RANGE_DAYS . ' días: divide la consulta.');
        }

        return [$fromDate, $toDate, $basis];
    }

    /** @throws WorkOrderException */
    private function localDate(mixed $value, string $tz, string $field): CarbonImmutable
    {
        $value = is_string($value) ? trim($value) : '';
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? CarbonImmutable::createFromFormat('!Y-m-d', $value, $tz) : false;

        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new WorkOrderException('invalid_filters', "{$field} debe ser una fecha válida con formato YYYY-MM-DD.");
        }

        return $date;
    }

    /**
     * service_date es una fecha local del taller; created_at se guarda en la
     * zona de la aplicación: el día local [00:00, 24:00) se convierte a ella.
     */
    private function filterDates(Builder $query, Store $store, CarbonImmutable $from, CarbonImmutable $to, string $basis): void
    {
        if ($basis === self::BASIS_SERVICE) {
            $query->whereDate('work_orders.service_date', '>=', $from->format('Y-m-d'))
                ->whereDate('work_orders.service_date', '<=', $to->format('Y-m-d'));

            return;
        }

        $appTz = config('app.timezone');
        $query->where('work_orders.created_at', '>=', $from->startOfDay()->setTimezone($appTz))
            ->where('work_orders.created_at', '<', $to->addDay()->startOfDay()->setTimezone($appTz));
    }

    /** Último kilometraje no nulo del vehículo en ESTE taller (por fecha de servicio e id). */
    private function lastMileage(Store $store, string $plate): ?array
    {
        $order = $this->orders($store)
            ->without(['vehicle', 'items'])
            ->whereHas('vehicle', fn ($q) => $q->where('plate', $plate))
            ->whereNotNull('mileage')
            ->first();

        return $order ? ['mileage' => $order->mileage, 'order_id' => $order->id, 'service_date' => $order->service_date->format('Y-m-d')] : null;
    }
}
