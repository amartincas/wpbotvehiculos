<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un intento de envío del informe de una orden: destinatario, revisión,
 * canal (texto en ventana de 24 h o plantilla aprobada), instantánea exacta
 * del cuerpo enviado a Meta, estado y resultado.
 *
 * Estados: queued → sent | failed | unknown_outcome; luego, por webhook,
 * delivered / read (ver App\Support\DeliveryStatus). failed sin wamid es un
 * fallo definitivo (Meta nunca tuvo el mensaje); unknown_outcome significa
 * que la petición pudo llegar a Meta y no hay confirmación: no se reintenta
 * solo.
 */
class WorkOrderReportDelivery extends Model
{
    use BelongsToStore;

    public const QUEUED = 'queued';
    public const SENT = 'sent';
    public const DELIVERED = 'delivered';
    public const READ = 'read';
    public const FAILED = 'failed';
    public const UNKNOWN = 'unknown_outcome';

    /** En curso: bloquea otro envío de la misma orden, revisión y destinatario. */
    public const IN_FLIGHT = [self::QUEUED];

    /** Entrega confirmada por Meta (al menos aceptada). */
    public const SUCCESS = [self::SENT, self::DELIVERED, self::READ];

    /** @deprecated Usar IN_FLIGHT / SUCCESS. Se conserva por compatibilidad de lectura. */
    public const ACTIVE_STATUSES = [self::QUEUED, self::SENT, self::DELIVERED, self::READ];

    public const KIND_FIRST = 'first';
    public const KIND_RETRY = 'retry';
    public const KIND_RESEND = 'resend';

    public const CHANNEL_TEXT = 'text';
    public const CHANNEL_TEMPLATE = 'template';

    /** Códigos de fallo o resultado (error_code). */
    public const ERROR_STALE_REVISION = 'stale_revision';
    public const ERROR_RECIPIENT_CHANGED = 'recipient_changed';
    public const ERROR_NOT_AUTHORIZED = 'not_authorized';
    public const ERROR_SNAPSHOT_MISMATCH = 'snapshot_mismatch';
    public const ERROR_SENDER_CHANGED = 'sender_changed';
    public const ERROR_NOT_CONFIGURED = 'not_configured';
    public const ERROR_TEMPLATE_UNAPPROVED = 'template_unapproved';
    public const ERROR_INTERRUPTED = 'interrupted_before_send';
    public const ERROR_META_REJECTED = 'meta_rejected';
    public const ERROR_META_FAILED = 'meta_failed';
    public const ERROR_NO_RESPONSE = 'no_response';
    public const ERROR_NO_SNAPSHOT = 'missing_snapshot';
    public const ERROR_ORDER_OPEN = 'order_open';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'attempted_at' => 'datetime',
            'authorized_at' => 'datetime',
            'responded_at' => 'datetime',
            'acknowledged_unknown' => 'boolean',
        ];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    /** Meta aceptó el mensaje (hay WAMID): un failed así es asíncrono, no local. */
    public function isAccepted(): bool
    {
        return filled($this->wamid);
    }
}
