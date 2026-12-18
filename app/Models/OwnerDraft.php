<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Propuesta del propietario con vista previa y botones. Nada se guarda sin
 * el botón «Confirmar»; el botón vuelve a validar todo al pulsarse.
 */
class OwnerDraft extends Model
{
    public const KIND_LINK_VEHICLE = 'link_vehicle';
    public const KIND_UNLINK_VEHICLE = 'unlink_vehicle';
    public const KIND_CREATE_RECORD = 'create_record';
    public const KIND_UPDATE_RECORD = 'update_record';
    public const KIND_DELETE_RECORD = 'delete_record';
    public const KIND_CREATE_REMINDER = 'create_reminder';
    public const KIND_UPDATE_REMINDER = 'update_reminder';
    public const KIND_CANCEL_REMINDER = 'cancel_reminder';

    public const PROPOSED = 'proposed';
    public const CONFIRMED = 'confirmed';
    public const CANCELLED = 'cancelled';
    public const SUPERSEDED = 'superseded';
    public const EXPIRED = 'expired';
    public const REJECTED = 'rejected';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'expires_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::PROPOSED && $this->expires_at->isFuture();
    }
}
