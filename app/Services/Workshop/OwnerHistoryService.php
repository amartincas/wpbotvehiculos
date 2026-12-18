<?php

namespace App\Services\Workshop;

use App\Models\Contact;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use App\Models\WorkOrder;
use App\Services\Owner\OwnerException;
use App\Services\Owner\OwnerVehicleService;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Historial UNIFICADO del propietario registrado, solo de vehículos que él
 * vinculó y confirmó:
 * - órdenes de talleres en las que SU número fue el cliente (procedencia:
 *   taller; con el nombre del taller);
 * - registros que él mismo declaró (procedencia: propietario, no verificados).
 * Cada entrada conserva su procedencia; nunca se mezclan ni se convierten.
 * La autorización se decide aquí y en OwnerVehicleService; la IA no elige
 * vehículos, órdenes ni registros ajenos.
 */
class OwnerHistoryService
{
    public const SOURCE_WORKSHOP = 'workshop';
    public const SOURCE_OWNER = 'owner_reported';

    public const DEFAULT_LIMIT = 10;
    public const MAX_LIMIT = 30;

    public function __construct(private readonly OwnerVehicleService $vehicles) {}

    /** @throws WorkOrderException si el teléfono no es un propietario registrado */
    public function ownerFor(string $phone): Contact
    {
        $contact = Contact::where('phone', Phone::normalize($phone))->first();

        if (!$contact?->isRegisteredOwner()) {
            throw new WorkOrderException('not_registered', 'La consulta de historial es solo para propietarios registrados.');
        }

        return $contact;
    }

    /** Vehículos vinculados y confirmados por el propietario. */
    public function vehicles(Contact $owner): Collection
    {
        return $this->vehicles->linkedVehicles($owner);
    }

    /**
     * Entradas más recientes primero (fecha del evento, luego registro).
     * Filtros: source (workshop|owner_reported), date_from, date_to (Y-m-d,
     * inclusivos), limit, offset. Totales sobre TODAS las coincidencias.
     *
     * @throws OwnerException
     */
    public function history(Contact $owner, ?Vehicle $vehicle = null, array $filters = []): array
    {
        $source = $filters['source'] ?? null;

        if ($source !== null && !in_array($source, [self::SOURCE_WORKSHOP, self::SOURCE_OWNER], true)) {
            throw new OwnerException('invalid_filters', 'source debe ser workshop u owner_reported.');
        }

        [$from, $to] = $this->range($filters);
        $limit = min(self::MAX_LIMIT, max(1, (int) ($filters['limit'] ?? self::DEFAULT_LIMIT)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));

        $orders = $source === self::SOURCE_OWNER ? collect() : $this->vehicles->visibleOrders($owner, $vehicle)
            ->when($from, fn ($q) => $q->whereDate('service_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('service_date', '<=', $to))
            ->with(['vehicle', 'items', 'store'])
            ->get()
            ->map(fn (WorkOrder $o) => $this->orderEntry($o));

        $records = $source === self::SOURCE_WORKSHOP ? collect() : VehicleMaintenanceRecord::active()
            ->where('contact_id', $owner->id)
            ->whereIn('vehicle_id', $vehicle ? [$vehicle->id] : $this->vehicles->linkedVehicles($owner)->pluck('id'))
            ->when($from, fn ($q) => $q->whereDate('event_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('event_date', '<=', $to))
            ->with('vehicle')
            ->get()
            ->map(fn (VehicleMaintenanceRecord $r) => $this->recordEntry($r));

        $all = $orders->concat($records)
            ->sortBy([['date', 'desc'], ['sort_key', 'desc']])
            ->values();

        $page = $all->slice($offset, $limit)->map(fn ($e) => array_diff_key($e, ['sort_key' => true]))->values();
        $hasMore = $offset + $page->count() < $all->count();

        return [
            'entries' => $page->all(),
            'count' => $all->count(),
            'workshop_entries' => $orders->count(),
            'owner_entries' => $records->count(),
            'workshop_total_known' => $this->sum($orders->pluck('total')),
            'owner_total_known' => $this->sum($records->pluck('amount')),
            'entries_without_amount' => $all->filter(fn ($e) => ($e['source'] === self::SOURCE_WORKSHOP ? $e['total'] : $e['amount']) === null)->count(),
            'has_more' => $hasMore,
            'next_offset' => $hasMore ? $offset + $page->count() : null,
        ];
    }

    private function orderEntry(WorkOrder $o): array
    {
        return [
            'source' => self::SOURCE_WORKSHOP,
            'source_label' => "Reportado por el taller {$o->store->name}",
            'order_id' => $o->id,
            'plate' => $o->vehicle->plate,
            'workshop' => $o->store->name,
            // Abierta = intervención en curso (no terminada); Finalizada = terminada.
            'status_label' => WorkOrder::STATUSES[$o->status] ?? $o->status,
            'date' => $o->service_date->format('Y-m-d'),
            'mileage' => $o->mileage,
            'services' => $o->items->map(fn ($i) => ['description' => $i->description, 'cost' => $i->cost !== null ? (float) $i->cost : null])->all(),
            'total' => $o->total(),
            'notes' => $o->notes,
            'next_service_date' => $o->next_service_date?->format('Y-m-d'),
            'next_service_mileage' => $o->next_service_mileage,
            'sort_key' => 'o' . str_pad((string) $o->id, 12, '0', STR_PAD_LEFT),
        ];
    }

    private function recordEntry(VehicleMaintenanceRecord $r): array
    {
        return [
            'source' => self::SOURCE_OWNER,
            'source_label' => 'Registrado por ti (no verificado)',
            'record_id' => $r->id,
            'plate' => $r->vehicle->plate,
            'event_type' => $r->event_type,
            'event_type_label' => $r->typeLabel(),
            'verification' => $r->verification_status,
            'date' => $r->event_date->format('Y-m-d'),
            'description' => $r->description,
            'provider' => $r->provider,
            'mileage' => $r->mileage,
            'amount' => $r->amount !== null ? (float) $r->amount : null,
            'notes' => $r->notes,
            'revision' => $r->revision,
            'sort_key' => 'r' . str_pad((string) $r->id, 12, '0', STR_PAD_LEFT),
        ];
    }

    private function sum(Collection $values): ?float
    {
        $known = $values->filter(fn ($v) => $v !== null);

        return $known->isEmpty() ? null : round((float) $known->sum(), 2);
    }

    /**
     * @return array{0: ?string, 1: ?string}
     *
     * @throws OwnerException
     */
    private function range(array $filters): array
    {
        $parse = function (mixed $value, string $field): ?string {
            if (blank($value)) {
                return null;
            }

            $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? CarbonImmutable::createFromFormat('!Y-m-d', $value) : false;

            if (!$date || $date->format('Y-m-d') !== $value) {
                throw new OwnerException('invalid_filters', "{$field} debe ser una fecha YYYY-MM-DD.");
            }

            return $value;
        };

        $from = $parse($filters['date_from'] ?? null, 'date_from');
        $to = $parse($filters['date_to'] ?? null, 'date_to');

        if ($from && $to && $to < $from) {
            throw new OwnerException('invalid_filters', 'date_to no puede ser anterior a date_from.');
        }

        return [$from, $to];
    }
}
