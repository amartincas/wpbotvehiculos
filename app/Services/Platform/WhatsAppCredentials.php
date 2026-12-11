<?php

namespace App\Services\Platform;

/**
 * Credenciales efectivas del número central de WhatsApp, todas de UNA sola
 * fuente (panel o .env): nunca se mezcla el phone_number_id de una con el
 * token de otra.
 */
final class WhatsAppCredentials
{
    public function __construct(
        public readonly string $phoneNumberId,
        public readonly string $accessToken,
        public readonly string $businessAccountId,
        public readonly string $displayPhone,
        public readonly string $source,
    ) {}

    /** Lo mínimo para operar la Cloud API. */
    public function isComplete(): bool
    {
        return $this->phoneNumberId !== '' && $this->accessToken !== '';
    }

    public function __debugInfo(): array
    {
        return [
            'phoneNumberId' => $this->phoneNumberId,
            'accessToken' => $this->accessToken === '' ? '' : '[redacted]',
            'businessAccountId' => $this->businessAccountId,
            'displayPhone' => $this->displayPhone,
            'source' => $this->source,
        ];
    }
}
