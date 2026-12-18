<?php

namespace App\Services\Owner;

/** Error de negocio del módulo del propietario (código estable + mensaje para el usuario). */
class OwnerException extends \RuntimeException
{
    /** @param  list<string>  $errors  detalle (p. ej. campos que faltan) */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }
}
