<?php

namespace App\Services\Platform;

/**
 * Resultado de probar credenciales contra un servicio externo (Meta o el
 * proveedor de IA). El mensaje nunca incluye secretos.
 *
 * - ok:          el servicio aceptó credenciales y configuración.
 * - auth:        el servicio rechazó la credencial (token / API key).
 * - config:      credencial aceptada pero configuración incorrecta
 *                (ID inexistente, modelo no disponible, número distinto…).
 * - unavailable: el servicio no respondió o falló de forma temporal
 *                (timeout, 429, 5xx). No dice nada de las credenciales.
 */
final class CheckResult
{
    public const OK = 'ok';
    public const AUTH = 'auth';
    public const CONFIG = 'config';
    public const UNAVAILABLE = 'unavailable';

    public function __construct(
        public readonly string $kind,
        public readonly string $message,
    ) {}

    public function ok(): bool
    {
        return $this->kind === self::OK;
    }

    /** El servicio rechazó de forma definitiva: no es un problema temporal. */
    public function rejected(): bool
    {
        return in_array($this->kind, [self::AUTH, self::CONFIG], true);
    }

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            self::OK => 'conexión correcta',
            self::AUTH => 'credencial rechazada',
            self::CONFIG => 'configuración incorrecta',
            self::UNAVAILABLE => 'servicio no disponible',
            default => 'sin verificar',
        };
    }

    /** Clasifica un HTTP fallido (sin respuesta exitosa) por su código. */
    public static function kindForHttpStatus(int $status): string
    {
        return match (true) {
            in_array($status, [401, 403], true) => self::AUTH,
            $status === 408, $status === 429, $status >= 500 => self::UNAVAILABLE,
            default => self::CONFIG,
        };
    }
}
