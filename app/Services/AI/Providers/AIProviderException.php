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

    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly string $provider = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
