<?php

namespace App\Models;

use App\Services\Admin\AuditedWrite;
use App\Services\Admin\ProtectedWriteException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Periodo de suscripción de un taller. Separado de Store::status: vencer o
 * desactivar la suscripción no cambia el estado del taller.
 *
 * Las suscripciones nuevas se activan con SubscriptionService, respaldadas
 * por exactamente un pago validado (subscription_payment_id UNIQUE). Las
 * filas históricas sin pago no cuentan cuando la regla de pago está activa
 * (config subscriptions.enforce_payment_rule).
 *
 * Periodo semiabierto [starts_at, ends_at), guardado en UTC.
 */
class StoreSubscription extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_CANCELLED];

    /** Campos que solo cambian dentro de SubscriptionService (AuditedWrite). */
    public const PROTECTED_FIELDS = [
        'store_id', 'subscription_payment_id', 'starts_at', 'ends_at', 'status',
        'deactivated_at', 'deactivated_by_user_id', 'deactivation_reason',
        'period_override', 'override_reason',
    ];

    protected $fillable = ['store_id', 'starts_at', 'ends_at', 'status', 'notes', 'created_by_user_id'];

    protected $attributes = ['status' => self::STATUS_ACTIVE];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'period_override' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (StoreSubscription $subscription) {
            if ($subscription->starts_at && $subscription->ends_at && $subscription->ends_at->lte($subscription->starts_at)) {
                throw new \InvalidArgumentException('La fecha de fin debe ser posterior a la de inicio.');
            }
        });

        static::creating(function (StoreSubscription $subscription) {
            if ($subscription->subscription_payment_id !== null && ! AuditedWrite::allows(AuditedWrite::SUBSCRIPTION)) {
                throw new ProtectedWriteException('Las suscripciones con pago se activan solo mediante SubscriptionService.');
            }
        });

        static::updating(function (StoreSubscription $subscription) {
            if ($subscription->isDirty(self::PROTECTED_FIELDS) && ! AuditedWrite::allows(AuditedWrite::SUBSCRIPTION)) {
                throw new ProtectedWriteException('El periodo y el estado de la suscripción se cambian solo mediante SubscriptionService.');
            }

            if ($subscription->getOriginal('status') === self::STATUS_CANCELLED && $subscription->isDirty(self::PROTECTED_FIELDS)) {
                throw new ProtectedWriteException('Una suscripción cancelada no se modifica ni se reactiva.');
            }
        });

        static::deleting(fn () => throw new ProtectedWriteException('Las suscripciones no se borran; se desactivan.'));
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id');
    }

    public static function enforcesPaymentRule(): bool
    {
        return (bool) config('subscriptions.enforce_payment_rule');
    }

    /** Vigente en $at. Con la regla de pago activa, además respaldada por un pago validado. */
    public function scopeCurrent(Builder $query, ?\DateTimeInterface $at = null): Builder
    {
        return $query->when(self::enforcesPaymentRule(), fn (Builder $q) => $q->withValidatedPayment())
            ->activeAt($at);
    }

    /** Activa y dentro de su periodo en $at (sin considerar el pago). */
    public function scopeActiveAt(Builder $query, ?\DateTimeInterface $at = null): Builder
    {
        $at ??= now();

        return $query->where('status', self::STATUS_ACTIVE)
            ->where('starts_at', '<=', $at)
            ->where('ends_at', '>', $at);
    }

    public function scopeWithValidatedPayment(Builder $query): Builder
    {
        return $query->whereHas('payment', fn (Builder $q) => $q->where('status', SubscriptionPayment::STATUS_VALIDATED));
    }

    public function isCurrent(?\DateTimeInterface $at = null): bool
    {
        $at ??= now();

        $inPeriod = $this->status === self::STATUS_ACTIVE && $this->starts_at <= $at && $this->ends_at > $at;

        if (! $inPeriod || ! self::enforcesPaymentRule()) {
            return $inPeriod;
        }

        return $this->payment?->isValidated() === true;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /** Datos del periodo para los eventos de auditoría. */
    public function auditSnapshot(): array
    {
        return [
            'status' => $this->status,
            'subscription_payment_id' => $this->subscription_payment_id,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'ends_at' => $this->ends_at?->toIso8601String(),
            'period_override' => (bool) $this->period_override,
            'deactivated_at' => $this->deactivated_at?->toIso8601String(),
        ];
    }
}
