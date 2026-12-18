<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Recordatorio de mantenimiento del propietario, por fecha y/o kilometraje.
 * Por fecha: se envía con un job diferido (SendOwnerReminder) que vuelve a
 * validar estado y versión. Por kilometraje: se avisa cuando el propietario
 * registra un kilometraje que lo alcanza.
 */
class OwnerReminder extends Model
{
    public const ACTIVE = 'active';
    public const PAUSED = 'paused';
    public const CANCELLED = 'cancelled';
    public const SENT = 'sent';
    /** No se pudo entregar de forma definitiva (Meta lo rechazó, sin plantilla aprobada o reintentos agotados). */
    public const FAILED = 'failed';

    public const STATUS_LABELS = [
        self::ACTIVE => 'Activo',
        self::PAUSED => 'Desactivado',
        self::CANCELLED => 'Cancelado',
        self::SENT => 'Enviado',
        self::FAILED => 'No entregado',
    ];

    /** Resultados de entrega en los que Meta pudo o no aceptar el mensaje (no se repite para no duplicarlo). */
    public const UNCONFIRMED_OUTCOMES = ['sending', 'uncertain'];

    /**
     * Etiqueta para el propietario. «sent» solo significa que Meta ACEPTÓ el
     * mensaje (devolvió WAMID); la entrega real la confirman después los
     * webhooks de estado en el mensaje local (delivered / read / failed).
     */
    public function statusLabel(): string
    {
        if ($this->status === self::FAILED && $this->delivery_outcome === 'expired_unsent') {
            return 'Vencido sin enviar';
        }

        if ($this->status !== self::SENT) {
            return self::STATUS_LABELS[$this->status] ?? $this->status;
        }

        if (in_array($this->delivery_outcome, self::UNCONFIRMED_OUTCOMES, true)) {
            return 'Envío no confirmado';
        }

        if ($this->delivery_outcome === 'mileage_reached_in_chat') {
            return 'Avisado en la conversación';
        }

        // Sin WAMID no hay prueba de que Meta lo aceptara (2xx sin identificador) ni webhook que lo confirme.
        if ($this->message !== null && blank($this->message->wamid)) {
            return 'Envío no confirmado';
        }

        return match ($this->message?->delivery_status) {
            'delivered' => 'Entregado',
            'read' => 'Leído',
            'failed' => 'No entregado (WhatsApp informó un fallo)',
            default => 'Aceptado por WhatsApp (entrega sin confirmar)',
        };
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(WhatsAppMessage::class, 'whatsapp_message_id');
    }

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'scheduled_for' => 'datetime',
            'sent_at' => 'datetime',
            // sendDue compara la versión con !==: el tipo no debe depender del driver.
            'version' => 'integer',
            'delivery_attempts' => 'integer',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
