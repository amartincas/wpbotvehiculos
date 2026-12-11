<?php

namespace App\Services\Platform;

/**
 * Proveedor de IA efectivo (compatible con Chat Completions de OpenAI).
 */
final class AiEndpoint
{
    public function __construct(
        public readonly string $provider,
        public readonly string $baseUrl,
        public readonly string $apiKey,
        public readonly string $model,
        public readonly int $timeout,
        public readonly string $source,
    ) {}

    public function __debugInfo(): array
    {
        return [
            'provider' => $this->provider,
            'baseUrl' => $this->baseUrl,
            'apiKey' => '[redacted]',
            'model' => $this->model,
            'timeout' => $this->timeout,
            'source' => $this->source,
        ];
    }
}
