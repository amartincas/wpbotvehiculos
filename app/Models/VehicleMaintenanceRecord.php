<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trabajo, reparación o compra DECLARADO por el propietario (fuera de los
 * talleres de la plataforma). Siempre owner_reported y unverified: no es una
 * orden de taller ni un trabajo certificado. Eliminar = marcar deleted_at
 * (se conserva para trazabilidad).
 */
class VehicleMaintenanceRecord extends Model
{
    public const SOURCE_OWNER_REPORTED = 'owner_reported';
    public const UNVERIFIED = 'unverified';

    public const TYPES = [
        'maintenance' => 'Mantenimiento',
        'repair' => 'Reparación',
        'component_replacement' => 'Cambio de componente',
        'part_purchase' => 'Compra de repuesto',
        'inspection' => 'Revisión / inspección',
        'other' => 'Otro',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'amount' => 'decimal:2',
            'deleted_at' => 'datetime',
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
        return $query->whereNull('deleted_at');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->event_type] ?? $this->event_type;
    }
}
