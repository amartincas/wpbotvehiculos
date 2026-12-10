<?php

namespace App\Services\AI\Providers;

use Illuminate\Support\Facades\Log;

/**
 * Intenta el proveedor primario y, si falla (timeout, conexión, error de API
 * o respuesta inválida), repite la MISMA llamada con el fallback.
 *
 * La conversación viaja completa en $messages y el estado del negocio vive
 * en la BD (lo escriben los servicios del backend, no la IA), así que cambiar
 * de proveedor —incluso a mitad de una ronda de tools— no pierde ni reinicia
 * nada.
 */
class FallbackAIProvider implements AIProviderInterface
{
    /** @var AIProviderInterface[] */
    private array $providers;

    /**
     * Sin proveedores no falla al construir (el job debe poder resolverse
     * aunque la IA no esté configurada, p. ej. con el bot apagado): falla al
     * usarse, en chat().
     */
    public function __construct(AIProviderInterface ...$providers)
    {
        $this->providers = $providers;
    }

    public function name(): string
    {
        return implode('>', array_map(fn (AIProviderInterface $p) => $p->name(), $this->providers));
    }

    public function chat(array $messages, array $tools = []): AIResponse
    {
        if ($this->providers === []) {
            Log::error('AI_NOT_CONFIGURED: no hay proveedores de IA configurados');

            throw new AIProviderException(AIProviderException::NOT_CONFIGURED, 'No hay proveedores de IA configurados.');
        }

        $failures = [];

        foreach ($this->providers as $index => $provider) {
            try {
                $response = $provider->chat($messages, $tools);

                if ($index > 0) {
                    Log::warning('AI_FALLBACK: respuesta obtenida del proveedor de respaldo', [
                        'provider' => $provider->name(),
                        'previous_failures' => $failures,
                    ]);
                }

                return $response;
            } catch (AIProviderException $e) {
                $failures[] = ['provider' => $provider->name(), 'reason' => $e->reason, 'message' => mb_substr($e->getMessage(), 0, 300)];

                Log::warning('AI_PROVIDER_FAILED', end($failures));
            }
        }

        Log::error('AI_ALL_PROVIDERS_FAILED', ['failures' => $failures]);

        throw new AIProviderException(
            AIProviderException::ALL_FAILED,
            'Todos los proveedores de IA fallaron: ' . json_encode($failures),
        );
    }
}
