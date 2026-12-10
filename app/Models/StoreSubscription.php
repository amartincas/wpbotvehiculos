<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Periodo de suscripción de un taller (activación/renovación manual).
 * Separado de Store::status: vencer la suscripción no borra datos ni cambia
 * el estado operativo; solo deja de habilitar las operaciones del taller.
 */
class StoreSubscription extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_CANCELLED];

    protected $fillable = ['store_id', 'starts_at', 'ends_at', 'status', 'notes', 'created_by_user_id'];

    protected $attributes = ['status' => self::STATUS_ACTIVE];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (StoreSubscription $subscription) {
            if ($subscription->starts_at && $subscription->ends_at && $subscription->ends_at->lte($subscription->starts_at)) {
                throw new \InvalidArgumentException('La fecha de fin debe ser posterior a la de inicio.');
            }
        });
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function scopeCurrent(Builder $query, ?\DateTimeInterface $at = null): Builder
    {
        $at ??= now();

        return $query->where('status', self::STATUS_ACTIVE)
            ->where('starts_at', '<=', $at)
            ->where('ends_at', '>', $at);
    }

    public function isCurrent(?\DateTimeInterface $at = null): bool
    {
        $at ??= now();

        return $this->status === self::STATUS_ACTIVE && $this->starts_at <= $at && $this->ends_at > $at;
    }
}
