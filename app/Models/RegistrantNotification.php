<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aviso al responsable del taller y su estado de entrega. Lo escribe solo
 * RegistrantNotificationService.
 *
 * Estados:
 * - pending: espera intento (next_attempt_at indica cuándo).
 * - sending: un worker lo tomó. Si el proceso muere aquí, queda así: no se
 *   reintenta porque el mensaje pudo haber salido.
 * - sent: Meta lo aceptó (o se envió el texto/plantilla).
 * - failed: definitivo (sin ventana ni plantilla, rechazo de Meta o intentos agotados).
 * - uncertain: sin respuesta de Meta; pudo haberse entregado. No se reintenta.
 */
#[Fillable(['store_id', 'kind', 'dedupe_key', 'payload'])]
class RegistrantNotification extends Model
{
    public const KIND_WORKSHOP_ACTIVATED = 'workshop_activated';
    public const KIND_RECEIPT_REJECTED = 'payment_receipt_rejected';

    public const KIND_LABELS = [
        self::KIND_WORKSHOP_ACTIVATED => 'Taller activado',
        self::KIND_RECEIPT_REJECTED => 'Comprobante rechazado',
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_UNCERTAIN = 'uncertain';

    public const STATUS_LABELS = [
        self::STATUS_PENDING => 'Pendiente / reintento programado',
        self::STATUS_SENDING => 'Enviando',
        self::STATUS_SENT => 'Enviado',
        self::STATUS_FAILED => 'No enviado',
        self::STATUS_UNCERTAIN => 'Sin confirmar (no se reintenta)',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(WhatsAppMessage::class, 'whatsapp_message_id');
    }
}
