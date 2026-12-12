<?php

namespace App\Models;

use App\Support\Phone;
use Illuminate\Database\Eloquent\Model;

/**
 * Sesión de WhatsApp de un teléfono con el número central: contexto activo,
 * mensajes en espera de selección de contexto, ventana de 24 h y borrador de
 * registro de taller (registration_draft).
 * No define roles ni permisos (eso lo resuelve IdentityService).
 */
class WhatsAppSession extends Model
{
    protected $table = 'whatsapp_sessions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'context_expires_at' => 'datetime',
            'pending_messages' => 'array',
            'registration_draft' => 'array',
            'last_inbound_at' => 'datetime',
        ];
    }

    /**
     * Sesión del teléfono, creada si no existe. createOrFirst + índice único:
     * dos webhooks simultáneos no la duplican.
     */
    public static function forPhone(string $phone): self
    {
        return static::createOrFirst(['phone' => Phone::normalize($phone)]);
    }

    /** Registra un mensaje entrante: abre la ventana de 24 h. */
    public static function touchInbound(string $phone): void
    {
        static::forPhone($phone)->forceFill(['last_inbound_at' => now()])->save();
    }

    /** Dentro de la ventana de 24 h del número central → texto libre permitido. */
    public static function canReceiveFreeText(string $phone): bool
    {
        $last = static::where('phone', Phone::normalize($phone))->value('last_inbound_at');

        return $last !== null && \Illuminate\Support\Carbon::parse($last)->gt(now()->subHours(24));
    }
}
