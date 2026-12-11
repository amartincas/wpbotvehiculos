<?php

namespace App\Services\AI\Providers;

use RuntimeException;

/**
 * Fallo de un proveedor de IA (timeout, conexión, error HTTP, respuesta
 * inválida o proveedor no configurado). `reason` es estable para logs.
 */
class AIProviderException extends RuntimeException
{
    public const TIMEOUT = 'timeout';
    public const CONNECTION = 'connection';
    public const HTTP_ERROR = 'http_error';
    public const INVALID_RESPONSE = 'invalid_response';
    public const NOT_CONFIGURED = 'not_configured';
    public const ALL_FAILED = 'all_providers_failed';

    /** Causas derivadas (para logs y para decidir el paso al siguiente proveedor). */
    public const CAUSE_AUTH = 'auth';
    public const CAUSE_RATE_LIMITED = 'rate_limited';
    public const CAUSE_SERVER_ERROR = 'server_error';
    public const CAUSE_NOT_FOUND = 'not_found';
    public const CAUSE_INVALID_REQUEST = 'invalid_request';

    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly string $provider = '',
        ?\Throwable $previous = null,
        public readonly ?int $status = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Causa estable: auth (401/403), rate_limited (429), server_error (5xx),
     * not_found (404: modelo o endpoint), invalid_request (400/413/422: la
     * solicitud misma es inválida), o el `reason` para fallos sin HTTP.
     */
    public function cause(): string
    {
        if ($this->reason !== self::HTTP_ERROR || $this->status === null) {
            return $this->reason;
        }

        return match (true) {
            in_array($this->status, [401, 403], true) => self::CAUSE_AUTH,
            $this->status === 429 => self::CAUSE_RATE_LIMITED,
            $this->status >= 500 => self::CAUSE_SERVER_ERROR,
            $this->status === 404 => self::CAUSE_NOT_FOUND,
            in_array($this->status, [400, 413, 422], true) => self::CAUSE_INVALID_REQUEST,
            default => self::HTTP_ERROR,
        };
    }

    /**
     * Un error de la SOLICITUD (entrada inválida, contexto demasiado largo,
     * esquema de tools rechazado) se repetiría igual con otro proveedor: no
     * se pasa al siguiente. Los fallos del proveedor (credencial, modelo,
     * límite, caída, timeout, respuesta inválida) sí.
     */
    public function allowsFallback(): bool
    {
        return $this->cause() !== self::CAUSE_INVALID_REQUEST;
    }
}
