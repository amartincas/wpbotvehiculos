<?php

namespace App\Services\Owner;

use App\Models\Contact;
use App\Models\OwnerActivityEvent;
use App\Models\OwnerVehicle;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Vehículos del propietario. El acceso a un vehículo exige un vínculo
 * CONFIRMADO por el propio propietario con botón (owner_vehicles). Conocer
 * una placa no da acceso a nada de terceros: con el vínculo, el propietario
 * ve SOLO las órdenes en que su número fue el cliente y sus propios
 * registros. Ni vehicle_owners (propiedad declarada por talleres) ni haber
 * sido cliente vinculan un vehículo de forma automática.
 */
class OwnerVehicleService
{
    public const SUBJECT = 'owner_vehicle';

    /**
     * Contactos que son el MISMO número del propietario: el suyo y, si es un
     * móvil colombiano (57 + 3XXXXXXXXX), el escrito sin indicativo. Es la
     * identidad canónica que ya usan los informes (Phone::reportRecipient):
     * un taller que anotó 3XXXXXXXXX dejó la orden en ese contacto.
     *
     * @return list<int>
     */
    public function contactIds(Contact $owner): array
    {
        $phones = [$owner->phone];

        if (preg_match('/^57(3\d{9})$/', $owner->phone, $m)) {
            $phones[] = $m[1];
        }

        return Contact::whereIn('phone', $phones)->pluck('id')->all();
    }

    /** Vehículos con vínculo activo, por placa. */
    public function linkedVehicles(Contact $owner): Collection
    {
        return Vehicle::query()
            ->whereIn('id', OwnerVehicle::active()->where('contact_id', $owner->id)->select('vehicle_id'))
            ->orderBy('plate')
            ->get();
    }

    /**
     * Placas de órdenes en que su número fue el cliente y que aún no vinculó
     * (son datos suyos: solo se sugieren; vincular exige confirmar).
     *
     * @return list<string>
     */
    public function suggestions(Contact $owner): array
    {
        return Vehicle::query()
            ->whereHas('workOrders', fn ($q) => $q->withoutGlobalScope('store')->whereIn('customer_contact_id', $this->contactIds($owner)))
            ->whereNotIn('id', OwnerVehicle::active()->where('contact_id', $owner->id)->select('vehicle_id'))
            ->orderBy('plate')
            ->pluck('plate')
            ->all();
    }

    /**
     * Vehículo vinculado por placa. El error no revela si la placa existe ni
     * si tiene órdenes de otros.
     *
     * @throws OwnerException
     */
    public function linkedVehicle(Contact $owner, ?string $plate): Vehicle
    {
        $plate = Vehicle::normalizePlate($plate);

        if ($plate === '') {
            throw new OwnerException('missing_fields', 'Indica la placa del vehículo.', ['plate']);
        }

        $vehicle = Vehicle::where('plate', $plate)
            ->whereIn('id', OwnerVehicle::active()->where('contact_id', $owner->id)->select('vehicle_id'))
            ->first();

        return $vehicle ?? throw new OwnerException('not_linked', "No tienes vinculado el vehículo {$plate}. Para consultarlo o registrar algo, primero vincúlalo y confírmalo con el botón.");
    }

    /**
     * Órdenes de taller visibles para el propietario: de vehículos que tiene
     * vinculados y en las que su número fue el cliente. Nunca otras.
     */
    public function visibleOrders(Contact $owner, ?Vehicle $vehicle = null)
    {
        return WorkOrder::withoutGlobalScope('store')
            ->whereIn('customer_contact_id', $this->contactIds($owner))
            ->whereIn('vehicle_id', $vehicle
                ? [$vehicle->id]
                : OwnerVehicle::active()->where('contact_id', $owner->id)->select('vehicle_id'));
    }

    /** @throws OwnerException */
    public function validatePlate(?string $plate): string
    {
        if (!Vehicle::isValidPlate($plate)) {
            throw new OwnerException('invalid_plate', 'La placa no es válida: se esperan entre 5 y 8 letras o números.');
        }

        return Vehicle::normalizePlate($plate);
    }

    public function isLinked(Contact $owner, string $plate): bool
    {
        return OwnerVehicle::active()
            ->where('contact_id', $owner->id)
            ->whereHas('vehicle', fn ($q) => $q->where('plate', Vehicle::normalizePlate($plate)))
            ->exists();
    }

    /** Crea (o reactiva) el vínculo. Idempotente. */
    public function link(Contact $owner, string $plate, ?string $reference): OwnerVehicle
    {
        return DB::transaction(function () use ($owner, $plate, $reference) {
            $vehicle = Vehicle::createOrFirst(['plate' => $this->validatePlate($plate)]);
            $link = OwnerVehicle::where('contact_id', $owner->id)->where('vehicle_id', $vehicle->id)->lockForUpdate()->first();

            if ($link?->status === OwnerVehicle::ACTIVE) {
                return $link;
            }

            $link ??= new OwnerVehicle(['contact_id' => $owner->id, 'vehicle_id' => $vehicle->id]);
            $link->forceFill(['status' => OwnerVehicle::ACTIVE, 'linked_at' => now(), 'removed_at' => null])->save();

            OwnerActivityEvent::record($owner->id, self::SUBJECT, $link->id, 'linked', ['plate' => $vehicle->plate], $reference);

            return $link;
        });
    }

    /**
     * Retira el vínculo. Sus registros y recordatorios se conservan; los
     * recordatorios activos quedan SUSPENDIDOS (desactivados) en la misma
     * transacción y no se reactivan solos si lo vuelve a vincular.
     *
     * @throws OwnerException
     */
    public function unlink(Contact $owner, string $plate, ?string $reference): OwnerVehicle
    {
        return DB::transaction(function () use ($owner, $plate, $reference) {
            $vehicle = $this->linkedVehicle($owner, $plate);
            $link = OwnerVehicle::where('contact_id', $owner->id)->where('vehicle_id', $vehicle->id)->lockForUpdate()->firstOrFail();

            if ($link->status !== OwnerVehicle::ACTIVE) {
                throw new OwnerException('not_linked', "El vehículo {$vehicle->plate} ya no estaba vinculado.");
            }

            $link->forceFill(['status' => OwnerVehicle::REMOVED, 'removed_at' => now()])->save();
            // Resuelto en tiempo de ejecución: OwnerReminderService depende de este servicio.
            $suspended = app(OwnerReminderService::class)->suspendForVehicle($owner, $vehicle, $reference);
            OwnerActivityEvent::record($owner->id, self::SUBJECT, $link->id, 'unlinked', ['plate' => $vehicle->plate, 'suspended_reminders' => $suspended], $reference);

            return $link;
        });
    }
}
