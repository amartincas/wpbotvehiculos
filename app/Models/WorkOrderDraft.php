<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Propuesta de orden de trabajo PENDIENTE de aprobación. No es una orden:
 * nada se escribe en work_orders hasta que el mecánico o el usuario del
 * taller aprueba explícitamente la versión que vio en la vista previa.
 *
 * version sube cada vez que cambia la propuesta: una aprobación de una
 * versión anterior se rechaza (exige nueva aprobación).
 */
class WorkOrderDraft extends Model
{
    use BelongsToStore;

    public const COLLECTING = 'collecting'; // faltan datos obligatorios
    public const PROPOSED = 'proposed';     // vista previa presentada
    public const CORRECTING = 'correcting'; // el mecánico pulsó «Corregir» sobre la versión vigente
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const EXPIRED = 'expired';

    public const ACTIVE = [self::COLLECTING, self::PROPOSED, self::CORRECTING];

    public const TTL_HOURS = 24;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'version' => 'integer',
            'decided_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::ACTIVE)->where('expires_at', '>', now());
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true) && $this->expires_at->isFuture();
    }
}
