<?php

namespace App\Support;

/**
 * Normalización única de teléfonos: solo dígitos, con código de país (el
 * formato `wa_id` de WhatsApp). Toda identidad por teléfono pasa por aquí
 * para que un mismo número produzca siempre la misma clave.
 */
final class Phone
{
    public const MIN_DIGITS = 8;
    public const MAX_DIGITS = 15;

    public static function normalize(?string $phone): string
    {
        return preg_replace('/\D+/', '', (string) $phone);
    }

    public static function isValid(?string $phone): bool
    {
        $digits = strlen(self::normalize($phone));

        return $digits >= self::MIN_DIGITS && $digits <= self::MAX_DIGITS;
    }

    /** @throws \InvalidArgumentException si no es un teléfono válido */
    public static function normalizeOrFail(?string $phone): string
    {
        if (!self::isValid($phone)) {
            throw new \InvalidArgumentException('Teléfono inválido: se esperan entre ' . self::MIN_DIGITS . ' y ' . self::MAX_DIGITS . ' dígitos con código de país.');
        }

        return self::normalize($phone);
    }

    /**
     * Identidad canónica del DESTINATARIO de informes y de los
     * consentimientos de comunicaciones operativas (work_notifications):
     * un móvil colombiano escrito sin indicativo (10 dígitos que empiezan
     * por 3) recibe el 57; cualquier otro número queda solo normalizado.
     *
     * Se aplica ÚNICAMENTE al envío de informes y a esos consentimientos;
     * no cambia contactFor() ni los contactos existentes. Así la revocación
     * que llega por WhatsApp (siempre con indicativo) y el destinatario de un
     * informe escrito sin él resuelven el mismo contacto.
     */
    public static function reportRecipient(?string $phone): string
    {
        $digits = self::normalize($phone);

        return preg_match('/^3\d{9}$/', $digits) ? '57' . $digits : $digits;
    }

    /** Número central de la plataforma (normalizado) o '' si no está configurado. */
    public static function platform(): string
    {
        return self::normalize(\App\Services\Platform\PlatformSettings::whatsapp()->displayPhone);
    }
}
