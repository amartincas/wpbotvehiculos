<?php

namespace App\Support;

/**
 * Transiciones permitidas del estado de entrega de un mensaje saliente,
 * comunes a WorkOrderReportDelivery.status y WhatsAppMessage.delivery_status.
 *
 * No es un ranking lineal: «failed» tiene dos significados que se distinguen
 * por si Meta aceptó el mensaje (hay WAMID):
 * - failed SIN aceptación (fallo local o rechazo síncrono de Meta): Meta
 *   nunca tuvo el mensaje. Es terminal: ningún webhook lo cambia.
 * - failed CON aceptación (Meta lo aceptó y luego informó el fallo): solo
 *   una prueba positiva de recepción (delivered/read) lo supera; un «sent»
 *   atrasado no.
 *
 * Desde «pending» (null, queued o sending) y «unknown» se acepta cualquier
 * resultado; sent → delivered | read | failed; delivered → read; read es
 * terminal. Un webhook duplicado o atrasado nunca retrocede un estado.
 */
final class DeliveryStatus
{
    public const SENDING = 'sending';
    public const UNKNOWN = 'unknown';
    public const SENT = 'sent';
    public const DELIVERED = 'delivered';
    public const READ = 'read';
    public const FAILED = 'failed';

    /** Estados de mensajes que NO se confirmaron como enviados (fuera del historial de la IA). */
    public const UNCONFIRMED = [self::SENDING, self::FAILED, self::UNKNOWN];

    private const ALLOWED = [
        'pending' => [self::SENT, self::DELIVERED, self::READ, self::FAILED, self::UNKNOWN],
        self::UNKNOWN => [self::SENT, self::DELIVERED, self::READ, self::FAILED],
        self::SENT => [self::DELIVERED, self::READ, self::FAILED],
        self::DELIVERED => [self::READ],
        self::READ => [],
    ];

    /**
     * Estado siguiente o null si la transición no está permitida (se ignora).
     *
     * @param string|null $current  estado actual (acepta queued, sending, unknown_outcome o null)
     * @param string      $incoming sent | delivered | read | failed | unknown
     * @param bool        $accepted Meta aceptó el mensaje (existe WAMID)
     */
    public static function next(?string $current, string $incoming, bool $accepted): ?string
    {
        $incoming = $incoming === 'unknown_outcome' ? self::UNKNOWN : $incoming;
        $state = self::normalize($current);

        $allowed = $state === self::FAILED
            ? ($accepted ? [self::DELIVERED, self::READ] : [])
            : (self::ALLOWED[$state] ?? []);

        return in_array($incoming, $allowed, true) ? $incoming : null;
    }

    private static function normalize(?string $status): string
    {
        return match ($status) {
            null, '', 'queued', self::SENDING, 'pending' => 'pending',
            'unknown_outcome' => self::UNKNOWN,
            default => $status,
        };
    }
}
