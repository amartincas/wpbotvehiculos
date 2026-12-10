<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Periodo de propiedad DECLARADA de un vehículo. Un cambio de propietario
 * cierra el periodo vigente (ended_at) y abre otro: no se sobrescribe. No
 * concede acceso a historiales (el propietario consulta solo las órdenes en
 * las que fue cliente).
 */
class VehicleOwner extends Model
{
    public const SOURCE_WORKSHOP_DECLARED = 'workshop_declared';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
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

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->whereNull('ended_at');
    }
}
