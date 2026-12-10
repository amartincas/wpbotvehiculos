<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Corrección de una orden: quién, cuándo, por qué canal y qué cambió (antes → después). Solo inserción. */
class WorkOrderRevision extends Model
{
    use BelongsToStore;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['changes' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('El historial de cambios no se modifica.'));
        static::deleting(fn () => throw new \LogicException('El historial de cambios no se elimina.'));
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }
}
