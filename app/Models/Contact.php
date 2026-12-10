<?php

namespace App\Models;

use App\Support\Phone;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Identidad de una persona por teléfono normalizado (único), independiente
 * de `User` (cuentas del panel). Un mismo contacto puede ser personal de
 * varios talleres (store_managers, por teléfono) y propietario registrado.
 * Los roles se consultan con App\Services\Identity\IdentityService.
 */
#[Fillable(['phone', 'name'])]
class Contact extends Model
{
    protected function casts(): array
    {
        return [
            'owner_registered_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Contact $contact) {
            $contact->phone = Phone::normalizeOrFail($contact->phone);
        });
    }

    /** Pertenencias a talleres (todas, activas o no), por teléfono. */
    public function storeMemberships(): HasMany
    {
        return $this->hasMany(StoreManager::class, 'phone', 'phone');
    }

    public function consents(): HasMany
    {
        return $this->hasMany(ContactConsent::class);
    }

    /** Órdenes en las que este contacto fue el cliente (de cualquier taller). */
    public function workOrders(): HasMany
    {
        return $this->hasMany(WorkOrder::class, 'customer_contact_id');
    }

    public function isRegisteredOwner(): bool
    {
        return $this->owner_registered_at !== null;
    }
}
