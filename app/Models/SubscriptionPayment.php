<?php

namespace App\Models;

use App\Services\Admin\AuditedWrite;
use App\Services\Admin\ProtectedWriteException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Pago de suscripción registrado manualmente. Ningún pago se edita: solo
 * cambia de estado mediante SubscriptionService, por transiciones completas:
 *
 *   received  → validated  (validated_at, validated_by_user_id, validation_note)
 *   received  → rejected   (rejected_at, rejected_by_user_id, rejection_reason)
 *   validated → rejected   (reversión: mismos campos; validated_* intactos)
 *
 * Cualquier otro cambio (monto, moneda, método, referencia, fecha, copia del
 * plan, taller, notas…) se rechaza siempre. Un pago erróneo se rechaza y se
 * registra uno nuevo con replaces_payment_id.
 */
class SubscriptionPayment extends Model
{
    public const STATUS_RECEIVED = 'received';
    public const STATUS_VALIDATED = 'validated';
    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [self::STATUS_RECEIVED, self::STATUS_VALIDATED, self::STATUS_REJECTED];

    public const VALIDATION_FIELDS = ['status', 'validated_at', 'validated_by_user_id', 'validation_note'];
    public const REJECTION_FIELDS = ['status', 'rejected_at', 'rejected_by_user_id', 'rejection_reason'];

    protected $fillable = [
        'store_id', 'plan_code', 'duration_value', 'duration_unit',
        'amount', 'currency', 'method', 'reference', 'received_at',
        'replaces_payment_id', 'notes', 'created_by_user_id',
    ];

    protected $attributes = ['status' => self::STATUS_RECEIVED];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'duration_value' => 'integer',
            'received_at' => 'date',
            'validated_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (SubscriptionPayment $payment) {
            if (! AuditedWrite::allows(AuditedWrite::PAYMENT)) {
                throw new ProtectedWriteException('Los pagos se registran solo mediante SubscriptionService.');
            }

            if ($payment->status !== self::STATUS_RECEIVED
                || $payment->validated_at || $payment->validated_by_user_id || $payment->validation_note
                || $payment->rejected_at || $payment->rejected_by_user_id || $payment->rejection_reason) {
                throw new ProtectedWriteException('Un pago nuevo nace en estado recibido, sin validación ni rechazo.');
            }
        });

        static::updating(function (SubscriptionPayment $payment) {
            if (! AuditedWrite::allows(AuditedWrite::PAYMENT)) {
                throw new ProtectedWriteException('Los pagos no se modifican fuera de SubscriptionService.');
            }

            $from = $payment->getOriginal('status');
            $to = $payment->status;

            $allowed = match ("{$from}>{$to}") {
                self::STATUS_RECEIVED . '>' . self::STATUS_VALIDATED => self::VALIDATION_FIELDS,
                self::STATUS_RECEIVED . '>' . self::STATUS_REJECTED,
                self::STATUS_VALIDATED . '>' . self::STATUS_REJECTED => self::REJECTION_FIELDS,
                default => throw new ProtectedWriteException("Transición de pago no permitida: {$from} → {$to}."),
            };

            $dirty = array_diff(array_keys($payment->getDirty()), ['updated_at']);
            $forbidden = array_diff($dirty, $allowed);

            if ($forbidden !== []) {
                throw new ProtectedWriteException('Campos de pago inmutables: ' . implode(', ', $forbidden) . '.');
            }

            foreach (array_diff($allowed, ['status']) as $field) {
                if (blank($payment->{$field})) {
                    throw new ProtectedWriteException("La transición {$from} → {$to} exige {$field}.");
                }
            }

            if ($from === self::STATUS_VALIDATED) {
                foreach (array_diff(self::VALIDATION_FIELDS, ['status']) as $field) {
                    if (blank($payment->{$field})) {
                        throw new ProtectedWriteException('La reversión debe conservar los datos de validación.');
                    }
                }
            }
        });

        static::deleting(fn () => throw new ProtectedWriteException('Los pagos no se borran.'));
    }

    /** Referencia normalizada: sin espacios sobrantes, en mayúsculas; vacía = NULL. */
    public static function normalizeReference(?string $reference): ?string
    {
        $reference = trim((string) preg_replace('/\s+/u', ' ', (string) $reference));

        return $reference === '' ? null : mb_strtoupper($reference);
    }

    /** 13–19 dígitos (ignorando espacios y guiones) que pasan Luhn: parece un número de tarjeta. */
    public static function looksLikeCardNumber(?string $reference): bool
    {
        $digits = preg_replace('/[\s-]/', '', (string) $reference);

        if (! preg_match('/^\d{13,19}$/', $digits)) {
            return false;
        }

        $sum = 0;
        $double = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $d = (int) $digits[$i];
            if ($double) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
            $double = ! $double;
        }

        return $sum % 10 === 0;
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** Suscripción que este pago respalda (como máximo una). */
    public function subscription(): HasOne
    {
        return $this->hasOne(StoreSubscription::class);
    }

    /** Comprobante de WhatsApp desde el que se registró (si lo hubo). */
    public function receipt(): HasOne
    {
        return $this->hasOne(PaymentReceipt::class);
    }

    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_payment_id');
    }

    public function isReceived(): bool
    {
        return $this->status === self::STATUS_RECEIVED;
    }

    public function isValidated(): bool
    {
        return $this->status === self::STATUS_VALIDATED;
    }

    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }

    /** Datos del pago para los eventos de auditoría. */
    public function auditSnapshot(): array
    {
        return [
            'status' => $this->status,
            'plan_code' => $this->plan_code,
            'duration_value' => $this->duration_value,
            'duration_unit' => $this->duration_unit,
            'amount' => (string) $this->amount,
            'currency' => $this->currency,
            'method' => $this->method,
            'reference' => $this->reference,
            'received_at' => $this->received_at?->toDateString(),
            'validated_at' => $this->validated_at?->toIso8601String(),
            'validated_by_user_id' => $this->validated_by_user_id,
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'rejected_by_user_id' => $this->rejected_by_user_id,
            'replaces_payment_id' => $this->replaces_payment_id,
        ];
    }
}
