<?php

namespace App\Services\Workshop;

/**
 * Error de negocio de órdenes/informes. `code` es estable (para tools y
 * tests); `errors` lista los datos inválidos o faltantes.
 */
class WorkOrderException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }
}
