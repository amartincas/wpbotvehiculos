<?php

namespace App\Services\Identity;

use App\Models\Contact;
use App\Models\Store;
use App\Models\StoreManager;
use Illuminate\Support\Collection;

/**
 * Lo que la plataforma sabe de un teléfono, calculado en backend a partir
 * de las fuentes de verdad (contacts y store_managers). Inmutable.
 */
final class PhoneIdentity
{
    /**
     * @param  Collection<int, StoreManager>  $memberships  pertenencias ACTIVAS, con su store cargado
     */
    public function __construct(
        public readonly string $phone,
        public readonly ?Contact $contact,
        public readonly Collection $memberships,
    ) {}

    public function isRegisteredOwner(): bool
    {
        return $this->contact?->isRegisteredOwner() ?? false;
    }

    /** @return Collection<int, Store> talleres a los que pertenece (activos o no comercialmente) */
    public function workshops(): Collection
    {
        return $this->memberships->map->store->filter()->values();
    }

    /** @return Collection<int, Store> talleres en los que puede operar ahora (estado + suscripción) */
    public function operableWorkshops(): Collection
    {
        return $this->workshops()->filter(fn (Store $store) => $store->canOperateWorkshop())->values();
    }

    public function belongsToWorkshop(int $storeId): bool
    {
        return $this->workshops()->contains('id', $storeId);
    }

    /** Sin pertenencias a talleres ni registro como propietario. */
    public function isUnregistered(): bool
    {
        return $this->memberships->isEmpty() && !$this->isRegisteredOwner();
    }

    /** @return list<string> roles: 'workshop' y/o 'owner'; [] si no está registrado */
    public function roles(): array
    {
        return array_values(array_filter([
            $this->memberships->isNotEmpty() ? 'workshop' : null,
            $this->isRegisteredOwner() ? 'owner' : null,
        ]));
    }
}
