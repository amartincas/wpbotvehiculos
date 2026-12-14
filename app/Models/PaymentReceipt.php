<?php

namespace App\Models;

use App\Services\Admin\AuditedWrite;
use App\Services\Admin\ProtectedWriteException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Comprobante de pago enviado por WhatsApp por el responsable de un taller
 * en registro. Es EVIDENCIA, no un pago: no valida nada ni activa talleres.
 *
 *   pending → linked    (el superadmin registró el pago desde él)
 *   pending → rejected  (con motivo)
 *
 * El archivo, el taller y el remitente no cambian nunca; no se borra. Solo
 * se escribe mediante PaymentReceiptService / SubscriptionService
 * (AuditedWrite::PAYMENT).
 */
class PaymentReceipt extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_LINKED = 'linked';
    public const STATUS_REJECTED = 'rejected';

    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'Pendiente de revisión',
        self::STATUS_LINKED => 'Pago registrado',
        self::STATUS_REJECTED => 'Rechazado',
    ];

    private const REVIEW_FIELDS = ['status', 'subscription_payment_id', 'reviewed_by_user_id', 'reviewed_at', 'rejection_reason'];

    protected $fillable = ['store_id', 'contact_id', 'sender_phone', 'wamid', 'media_type', 'mime_type', 'path', 'size_bytes'];

    protected $attributes = ['status' => self::STATUS_PENDING];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (PaymentReceipt $receipt) {
            if (! AuditedWrite::allows(AuditedWrite::PAYMENT) || $receipt->status !== self::STATUS_PENDING) {
                throw new ProtectedWriteException('Los comprobantes se reciben solo mediante PaymentReceiptService, en estado pendiente.');
            }
        });

        static::updating(function (PaymentReceipt $receipt) {
            if (! AuditedWrite::allows(AuditedWrite::PAYMENT)) {
                throw new ProtectedWriteException('Los comprobantes no se modifican fuera de los servicios de pago.');
            }

            if ($receipt->getOriginal('status') !== self::STATUS_PENDING || ! in_array($receipt->status, [self::STATUS_LINKED, self::STATUS_REJECTED], true)) {
                throw new ProtectedWriteException('Solo un comprobante pendiente se vincula o se rechaza.');
            }

            $forbidden = array_diff(array_keys($receipt->getDirty()), [...self::REVIEW_FIELDS, 'updated_at']);

            if ($forbidden !== []) {
                throw new ProtectedWriteException('Campos de comprobante inmutables: ' . implode(', ', $forbidden) . '.');
            }
        });

        static::deleting(fn () => throw new ProtectedWriteException('Los comprobantes no se borran.'));
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPayment::class, 'subscription_payment_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function label(): string
    {
        return "Comprobante #{$this->id} · " . $this->created_at?->setTimezone(\App\Services\Billing\SubscriptionService::billingTimezone())->format('d/m/Y H:i');
    }

    public function auditSnapshot(): array
    {
        return [
            'status' => $this->status,
            'media_type' => $this->media_type,
            'mime_type' => $this->mime_type,
            'size_bytes' => $this->size_bytes,
            'contact_id' => $this->contact_id,
            'subscription_payment_id' => $this->subscription_payment_id,
            'rejection_reason' => $this->rejection_reason,
        ];
    }
}
