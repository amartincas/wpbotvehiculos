<?php

namespace App\Services\Registration;

use App\Models\Store;

/** Resultado de confirmar un registro. */
final class RegistrationResult
{
    public const REGISTERED = 'registered';
    public const ALREADY_REGISTERED = 'already_registered';

    public function __construct(
        public readonly string $code,
        public readonly Store $store,
    ) {}
}
