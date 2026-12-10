<?php

namespace App\Services\AI\Providers;

use App\Models\WhatsAppPlatformSetting;

/**
 * Arma la cadena primario → fallback desde config('ai.agent').
 */
class AIProviderFactory
{
    public static function make(): AIProviderInterface
    {
        $providers = array_values(array_filter([
            self::primary(),
            self::fromConfig(config('ai.agent.fallback', [])),
        ]));

        return new FallbackAIProvider(...$providers);
    }

    private static function primary(): ?AIProviderInterface
    {
        $config = config('ai.agent.primary', []);

        // Sin key en .env se reutiliza la configurada en el panel de
        // plataforma, siempre que ese proveedor sea OpenAI.
        if (blank($config['api_key'] ?? null)) {
            $platform = WhatsAppPlatformSetting::current();

            if ($platform->ai_provider === 'openai' && filled($platform->ai_api_key)) {
                $config['api_key'] = $platform->ai_api_key;
                $config['model'] = $platform->ai_model ?: ($config['model'] ?? null);
            }
        }

        return self::fromConfig($config);
    }

    private static function fromConfig(array $config): ?AIProviderInterface
    {
        if (blank($config['api_key'] ?? null) || blank($config['model'] ?? null) || blank($config['base_url'] ?? null)) {
            return null;
        }

        return new OpenAICompatibleProvider(
            name: (string) ($config['name'] ?? 'provider'),
            baseUrl: (string) $config['base_url'],
            apiKey: (string) $config['api_key'],
            model: (string) $config['model'],
            timeout: (int) ($config['timeout'] ?? 25),
        );
    }
}
