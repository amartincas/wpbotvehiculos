<?php

namespace App\Services\Registration;

/**
 * Error de negocio del registro de talleres por WhatsApp. `errorCode` es
 * estable (para el manejador de botones, las herramientas y los tests);
 * `errors` lista los campos inválidos.
 */
class RegistrationException extends \RuntimeException
{
    public const INVALID_DATA = 'invalid_data';
    public const PLATFORM_PHONE = 'platform_phone';
    public const PENDING_EXISTS = 'pending_exists';
    public const NO_DRAFT = 'no_draft';
    public const EXPIRED = 'expired';
    public const STALE = 'stale_version';

    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }
}
