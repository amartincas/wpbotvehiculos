<?php

namespace App\Services\AI\Providers;

use Illuminate\Support\Facades\Log;

/**
 * Cadena de proveedores en orden de prioridad (la arma AIProviderFactory:
 * panel → AI_PRIMARY_* → AI_FALLBACK_*). Se crea una instancia por job
 * (binding no compartido), es decir, por mensaje del usuario: cada mensaje
 * nuevo empieza otra vez por el panel.
 *
 * - Cada proveedor se intenta UNA vez por llamada: no hay reintentos.
 * - Un proveedor que falló queda descartado durante el resto de ESTA
 *   instancia (las demás rondas de tools del mismo mensaje). Sin esto, un
 *   panel colgado sumaría su timeout en cada ronda (hasta 6 × 25 s más) y
 *   el job podría superar el --timeout=240 del worker: el worker lo corta y
 *   la cola lo reejecuta completo (tools y respuestas duplicadas).
 * - Ante un fallo del proveedor (credencial, modelo, límite, caída,
 *   timeout, respuesta inválida) se repite la MISMA llamada con el
 *   siguiente.
 * - Ante un error de la solicitud (400/413/422) no se pasa al siguiente: se
 *   repetiría igual. Se relanza tal cual (error controlado).
 * - Si todos fallan: AIProviderException ALL_FAILED (error controlado).
 *
 * La conversación viaja completa en $messages y el estado del negocio vive
 * en la BD (lo escriben los servicios del backend, no la IA), así que cambiar
 * de proveedor —incluso a mitad de una ronda de tools— no pierde ni reinicia
 * nada. Los logs llevan proveedor, fuente y causa; nunca claves.
 */
class FallbackAIProvider implements AIProviderInterface
{
    /** @var AIProviderInterface[] */
    private array $providers;

    /** @var array<int, true> índices que ya fallaron en esta instancia */
    private array $failed = [];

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
            if (isset($this->failed[$index])) {
                $failures[] = ['provider' => $provider->name(), 'source' => self::source($provider), 'skipped' => 'failed_earlier_in_this_message'];

                continue;
            }

            try {
                $response = $provider->chat($messages, $tools);

                if ($index > 0) {
                    Log::warning('AI_FALLBACK: respuesta obtenida del proveedor de respaldo', [
                        'provider' => $provider->name(),
                        'source' => self::source($provider),
                        'previous_failures' => $failures,
                    ]);
                } else {
                    Log::debug('AI_PROVIDER_USED', ['provider' => $provider->name(), 'source' => self::source($provider)]);
                }

                return $response;
            } catch (AIProviderException $e) {
                $failures[] = [
                    'provider' => $provider->name(),
                    'source' => self::source($provider),
                    'reason' => $e->reason,
                    'cause' => $e->cause(),
                    'status' => $e->status,
                    'message' => mb_substr($e->getMessage(), 0, 300),
                ];

                if (!$e->allowsFallback()) {
                    Log::warning('AI_REQUEST_REJECTED: solicitud inválida, no se prueba otro proveedor', end($failures));

                    throw $e;
                }

                $this->failed[$index] = true;

                Log::warning('AI_PROVIDER_FAILED', end($failures));
            }
        }

        Log::error('AI_ALL_PROVIDERS_FAILED', ['failures' => $failures]);

        throw new AIProviderException(
            AIProviderException::ALL_FAILED,
            'Todos los proveedores de IA fallaron: ' . json_encode($failures),
        );
    }

    private static function source(AIProviderInterface $provider): ?string
    {
        return $provider instanceof OpenAICompatibleProvider && $provider->source() !== '' ? $provider->source() : null;
    }
}
