<?php

namespace App\Services\Workshop;

use App\Models\Contact;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Support\Phone;
use Illuminate\Support\Collection;

/**
 * Historial del PROPIETARIO REGISTRADO: solo las órdenes en las que su
 * teléfono fue el cliente, de cualquier taller (con su procedencia). Un
 * propietario no registrado no puede consultar. La autorización se decide
 * aquí, en backend; la IA no elige vehículos ni órdenes.
 */
class OwnerHistoryService
{
    /** @throws WorkOrderException si el teléfono no es un propietario registrado */
    public function ownerFor(string $phone): Contact
    {
        $contact = Contact::where('phone', Phone::normalize($phone))->first();

        if (!$contact?->isRegisteredOwner()) {
            throw new WorkOrderException('not_registered', 'La consulta de historial es solo para propietarios registrados.');
        }

        return $contact;
    }

    /** Vehículos con órdenes en las que fue cliente. */
    public function vehicles(Contact $owner): Collection
    {
        return Vehicle::query()
            ->whereHas('workOrders', fn ($q) => $q->withoutGlobalScope('store')->where('customer_contact_id', $owner->id))
            ->orderBy('plate')
            ->get();
    }

    /** Órdenes del propietario (opcionalmente de una placa), más recientes primero. */
    public function history(Contact $owner, ?string $plate = null): Collection
    {
        return WorkOrder::withoutGlobalScope('store')
            ->where('customer_contact_id', $owner->id)
            ->when($plate !== null, fn ($q) => $q->whereHas('vehicle', fn ($v) => $v->where('plate', Vehicle::normalizePlate($plate))))
            ->with(['vehicle', 'items', 'store'])
            ->orderByDesc('service_date')
            ->orderByDesc('id')
            ->get();
    }
}
