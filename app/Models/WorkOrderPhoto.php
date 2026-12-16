<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Fotografía de un vehículo recibida por WhatsApp del personal de un taller.
 * Pertenece al TALLER (no al gestor remitente) y es opcional: nunca impide
 * abrir, modificar ni finalizar una orden, nunca se envía al propietario y
 * no forma parte del informe.
 *
 *   pending  → attached  (un gestor pulsó el botón de asociar; orden abierta)
 *   attached → pending   (retirada mientras la orden sigue abierta)
 *   pending  → expired   (venció sin asociarse; el archivo se elimina)
 *
 * Solo se escribe mediante WorkOrderPhotoService. El archivo vive en el
 * disco privado `local`.
 */
class WorkOrderPhoto extends Model
{
    use BelongsToStore;

    public const STATUS_PENDING = 'pending';
    public const STATUS_ATTACHED = 'attached';
    public const STATUS_EXPIRED = 'expired';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'pending_since' => 'datetime',
            'attached_at' => 'datetime',
            'expired_at' => 'datetime',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isAttached(): bool
    {
        return $this->status === self::STATUS_ATTACHED;
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(StoreManager::class, 'sender_store_manager_id');
    }

    public function attachedBy(): BelongsTo
    {
        return $this->belongsTo(StoreManager::class, 'attached_by_store_manager_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(WorkOrderPhotoEvent::class)->orderBy('id');
    }
}
