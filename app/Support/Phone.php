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

    /** Número central de la plataforma (normalizado) o '' si no está configurado. */
    public static function platform(): string
    {
        return self::normalize(\App\Services\Platform\PlatformSettings::whatsapp()->displayPhone);
    }
}
