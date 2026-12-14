<?php

namespace App\Models;

use App\Services\Admin\ProtectedWriteException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Evento administrativo inmutable (solo inserción) de un taller, pago o
 * suscripción: acción, autor, fecha, valores anteriores/nuevos y motivo.
 */
class StoreAuditEvent extends Model
{
    public const UPDATED_AT = null;

    public const SUBJECT_STORE = 'store';
    public const SUBJECT_SUBSCRIPTION = 'subscription';
    public const SUBJECT_PAYMENT = 'payment';
    public const SUBJECT_RECEIPT = 'payment_receipt';

    public const SOURCE_PANEL = 'panel';
    public const SOURCE_WHATSAPP_COMMAND = 'whatsapp_command';
    public const SOURCE_WHATSAPP_REGISTRATION = 'whatsapp_registration';
    public const SOURCE_SYSTEM = 'system';

    public const STORE_REGISTERED = 'store_registered';
    public const STORE_APPROVED = 'store_approved';
    public const STORE_REJECTED = 'store_rejected';
    public const STORE_DEMO_GRANTED = 'store_demo_granted';
    public const STORE_STATUS_CHANGED = 'store_status_changed';
    public const STORE_DEACTIVATED = 'store_deactivated';
    public const PAYMENT_RECORDED = 'payment_recorded';
    public const PAYMENT_VALIDATED = 'payment_validated';
    public const PAYMENT_REJECTED = 'payment_rejected';
    public const PAYMENT_VALIDATION_REVERTED = 'payment_validation_reverted';
    public const SUBSCRIPTION_ACTIVATED = 'subscription_activated';
    public const SUBSCRIPTION_DEACTIVATED = 'subscription_deactivated';
    public const SUBSCRIPTION_EXPIRY_CHANGED = 'subscription_expiry_changed';
    public const SUBSCRIPTION_PERIOD_OVERRIDE = 'subscription_period_override';
    public const LEGACY_SUBSCRIPTION_LINKED = 'legacy_subscription_linked';
    /** Aviso de activación al responsable (resultado del envío; uno por activación). */
    public const STORE_ACTIVATION_NOTIFIED = 'store_activation_notified';
    public const RECEIPT_RECEIVED = 'payment_receipt_received';
    public const RECEIPT_REJECTED = 'payment_receipt_rejected';
    /** Resultado final del aviso de comprobante rechazado al responsable. */
    public const RECEIPT_REJECTION_NOTIFIED = 'payment_receipt_rejection_notified';

    protected $fillable = ['store_id', 'subject_type', 'subject_id', 'action', 'before', 'after', 'reason', 'user_id', 'source'];

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new ProtectedWriteException('Los eventos de auditoría no se modifican.'));
        static::deleting(fn () => throw new ProtectedWriteException('Los eventos de auditoría no se borran.'));
    }

    public static function record(
        int $storeId,
        string $subjectType,
        int $subjectId,
        string $action,
        ?array $before,
        ?array $after,
        ?string $reason,
        ?User $user,
        string $source = self::SOURCE_PANEL,
    ): self {
        return self::create([
            'store_id' => $storeId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'action' => $action,
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'user_id' => $user?->id,
            'source' => $source,
        ]);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
