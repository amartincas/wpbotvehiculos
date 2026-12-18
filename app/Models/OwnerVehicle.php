<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Vínculo CONFIRMADO por el propietario (con botón) entre su contacto y un
 * vehículo. No concede acceso a órdenes de terceros: con el vínculo, el
 * propietario ve solo las órdenes en que su número fue el cliente y sus
 * propios registros. Distinto de VehicleOwner (propiedad declarada por talleres).
 */
class OwnerVehicle extends Model
{
    public const ACTIVE = 'active';
    public const REMOVED = 'removed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'linked_at' => 'datetime',
            'removed_at' => 'datetime',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::ACTIVE);
    }
}
