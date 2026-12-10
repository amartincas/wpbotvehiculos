<?php

namespace App\Services\Workshop;

use App\Models\Contact;
use App\Models\Store;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Consultas de un taller: SOLO sobre las órdenes que él registró. Un
 * vehículo o cliente "es del taller" si el taller tiene órdenes suyas; las
 * órdenes de otros talleres nunca se incluyen.
 */
class WorkshopQueryService
{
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

    /** Órdenes propias de un vehículo (por placa). */
    public function vehicleHistory(Store $store, string $plate): Collection
    {
        return $this->orders($store)
            ->whereHas('vehicle', fn ($q) => $q->where('plate', Vehicle::normalizePlate($plate)))
            ->get();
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
}
