<?php

namespace App\Services\AI\Providers;

use App\Services\Platform\AiEndpoint;
use App\Services\Platform\PlatformSettings;
use Illuminate\Support\Facades\Log;

/**
 * Arma la cadena de IA en orden de prioridad:
 *
 *   1. panel        — PlatformSettings::panelAi()   (Configuración Plataforma)
 *   2. env_primary  — PlatformSettings::envAi()     (AI_PRIMARY_*)
 *   3. env_fallback — PlatformSettings::fallbackAi() (AI_FALLBACK_*)
 *
 * Solo entran fuentes completas y habilitadas para el agente (hoy solo
 * OpenAI con el endpoint del catálogo). Dos fuentes idénticas (mismo
 * endpoint, modelo y API key) se usan una sola vez, para no repetir la misma
 * llamada. FallbackAIProvider recorre la cadena; no hay otra lógica de
 * selección ni de fallback de IA en la aplicación.
 */
class AIProviderFactory
{
    public const SOURCE_PANEL = 'panel';
    public const SOURCE_ENV_PRIMARY = 'env_primary';
    public const SOURCE_ENV_FALLBACK = 'env_fallback';

    public static function make(): AIProviderInterface
    {
        self::warnIfNotEnabled('primary');
        self::warnIfNotEnabled('fallback');

        $chain = [];

        foreach ([
            self::SOURCE_PANEL => PlatformSettings::panelAi(),
            self::SOURCE_ENV_PRIMARY => PlatformSettings::envAi(),
            self::SOURCE_ENV_FALLBACK => PlatformSettings::fallbackAi(),
        ] as $source => $endpoint) {
            if (!$endpoint) {
                continue;
            }

            $identity = hash('sha256', implode("\0", [rtrim($endpoint->baseUrl, '/'), $endpoint->model, $endpoint->apiKey]));
            $chain[$identity] ??= self::fromEndpoint($endpoint, $source);
        }

        return new FallbackAIProvider(...array_values($chain));
    }

    public static function fromEndpoint(AiEndpoint $endpoint, string $source = ''): OpenAICompatibleProvider
    {
        return new OpenAICompatibleProvider(
            name: $endpoint->provider,
            baseUrl: $endpoint->baseUrl,
            apiKey: $endpoint->apiKey,
            model: $endpoint->model,
            timeout: $endpoint->timeout,
            source: $source,
        );
    }

    /** Un proveedor del .env configurado pero no habilitado se ignora y se avisa (sin secretos). */
    private static function warnIfNotEnabled(string $role): void
    {
        $env = PlatformSettings::envEndpoint($role);

        if ($env['reason'] === PlatformSettings::ENV_AI_NOT_ENABLED) {
            Log::warning('AI_PROVIDER_NOT_ENABLED', ['role' => $role, 'provider' => $env['name']]);
        }
    }
}
