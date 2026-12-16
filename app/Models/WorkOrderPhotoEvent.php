<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trazabilidad de una fotografía: quién hizo qué y cuándo. Solo se insertan
 * filas (nunca se modifican).
 */
class WorkOrderPhotoEvent extends Model
{
    public const RECEIVED = 'received';
    public const PLATE_SET = 'plate_set';
    public const ATTACHED = 'attached';
    public const DETACHED = 'detached';
    public const RESENT = 'resent';
    public const EXPIRED = 'expired';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['details' => 'array', 'created_at' => 'datetime'];
    }

    public static function record(WorkOrderPhoto $photo, string $action, ?int $managerId = null, ?int $orderId = null, ?array $details = null): self
    {
        return self::create([
            'work_order_photo_id' => $photo->id,
            'store_id' => $photo->store_id,
            'work_order_id' => $orderId,
            'store_manager_id' => $managerId,
            'action' => $action,
            'details' => $details,
        ]);
    }

    public function photo(): BelongsTo
    {
        return $this->belongsTo(WorkOrderPhoto::class, 'work_order_photo_id');
    }
}
