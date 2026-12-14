<?php

namespace App\Services\Platform;

use App\Models\WhatsAppPlatformSetting;
use App\Support\Phone;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;

/**
 * Fuente ÚNICA de la configuración operativa de la plataforma: número
 * central de WhatsApp y proveedor de IA. Todo consumidor (envío, webhook,
 * descarga de media, agente, transcripción, panel, estado) pasa por aquí.
 *
 * Precedencia (por bloque, nunca campo a campo):
 *
 * WhatsApp
 *   1. Panel: si la fila de plataforma tiene Phone Number ID Y Access Token,
 *      se usan sus cuatro campos (ID, token, WABA, número visible).
 *   2. Si no, los cuatro del .env (WHATSAPP_*).
 *   En ejecución, WhatsAppService repite una llamada con el token del .env
 *   SOLO si Meta rechaza de forma definitiva la credencial del panel y el
 *   .env tiene el mismo phone_number_id (WhatsAppService::withCredentialFallback).
 *   META_APP_SECRET / META_VERIFY_TOKEN / META_GRAPH_VERSION: solo .env.
 *
 * IA (proveedor primario; en ejecución AIProviderFactory encadena
 * panel → AI_PRIMARY_* → AI_FALLBACK_* y pasa al siguiente si uno falla;
 * cada mensaje empieza de nuevo por el panel)
 *   1. Panel: proveedor habilitado para el agente (agent_compatible) +
 *      modelo + API key → endpoint de config('ai.providers.<proveedor>').
 *      Un proveedor guardado que no está habilitado se ignora.
 *   2. Si no, config('ai.agent.primary') (.env AI_PRIMARY_*).
 *   Respaldo: config('ai.agent.fallback') (.env AI_FALLBACK_*).
 *   Principal y respaldo del .env solo se usan si su `name` es un proveedor
 *   habilitado del catálogo con el mismo base_url (hoy solo OpenAI); si no,
 *   quedan deshabilitados, sin sustituirlos por otro proveedor.
 *
 * Los valores se leen en cada llamada a partir de
 * WhatsAppPlatformSetting::current() (memoizado por request / por job).
 */
final class PlatformSettings
{
    public const SOURCE_PANEL = 'panel';
    public const SOURCE_ENV = 'env';
    public const SOURCE_NONE = 'none';

    /** Estado de conexión de la configuración ACTIVA de un bloque. */
    public const CONNECTED = 'connected';
    public const FAILED = 'failed';
    public const UNVERIFIED = 'unverified';

    public const WHATSAPP_FIELDS = ['wa_phone_number_id', 'wa_business_account_id', 'wa_access_token', 'wa_display_phone'];
    public const AI_FIELDS = ['ai_provider', 'ai_model', 'ai_api_key'];

    public static function whatsapp(): WhatsAppCredentials
    {
        $settings = WhatsAppPlatformSetting::current();
        $panelToken = self::secret($settings, 'wa_access_token');

        if (filled($settings->wa_phone_number_id) && filled($panelToken)) {
            return new WhatsAppCredentials(
                phoneNumberId: (string) $settings->wa_phone_number_id,
                accessToken: (string) $panelToken,
                businessAccountId: (string) $settings->wa_business_account_id,
                displayPhone: (string) $settings->wa_display_phone,
                source: self::SOURCE_PANEL,
            );
        }

        return self::envWhatsApp();
    }

    /** Credenciales de WhatsApp del .env (source NONE si están incompletas). */
    public static function envWhatsApp(): WhatsAppCredentials
    {
        $env = new WhatsAppCredentials(
            phoneNumberId: (string) config('services.whatsapp.phone_number_id'),
            accessToken: (string) config('services.whatsapp.access_token'),
            businessAccountId: (string) config('services.whatsapp.business_account_id'),
            displayPhone: (string) config('services.whatsapp.display_phone'),
            source: self::SOURCE_ENV,
        );

        return $env->isComplete() ? $env : new WhatsAppCredentials(
            $env->phoneNumberId, $env->accessToken, $env->businessAccountId, $env->displayPhone, self::SOURCE_NONE,
        );
    }

    /**
     * Proveedores de IA habilitados para el agente: compatibles con su ciclo
     * de function calling, con endpoint y con modelos.
     *
     * @return array<string, array{label: string, base_url: string, models: list<string>}>
     */
    public static function aiProviders(): array
    {
        return array_filter(
            (array) config('ai.providers', []),
            fn ($cfg) => is_array($cfg)
                && ($cfg['agent_compatible'] ?? false) === true
                && filled($cfg['base_url'] ?? null)
                && !empty($cfg['models'] ?? []),
        );
    }

    /** Proveedor guardado en el panel que no está habilitado (se ignora), o null. */
    public static function ignoredPanelAiProvider(): ?string
    {
        $provider = (string) WhatsAppPlatformSetting::current()->ai_provider;

        return $provider !== '' && !array_key_exists($provider, self::aiProviders()) ? $provider : null;
    }

    /** Proveedor primario efectivo del agente, o null si no hay ninguno. */
    public static function aiPrimary(): ?AiEndpoint
    {
        return self::panelAi() ?? self::envAi();
    }

    /** Configuración de IA del panel, si está completa y su proveedor es soportado. */
    public static function panelAi(): ?AiEndpoint
    {
        $settings = WhatsAppPlatformSetting::current();
        $provider = (string) $settings->ai_provider;
        $config = self::aiProviders()[$provider] ?? null;
        $apiKey = self::secret($settings, 'ai_api_key');

        if (!$config || blank($apiKey) || blank($settings->ai_model)) {
            return null;
        }

        return self::endpoint($provider, $config['base_url'], (string) $apiKey, (string) $settings->ai_model, self::SOURCE_PANEL);
    }

    /** Proveedor primario del .env (AI_PRIMARY_*), si está completo y habilitado. */
    public static function envAi(): ?AiEndpoint
    {
        return self::envEndpoint('primary')['endpoint'];
    }

    /** Proveedor de respaldo del .env (AI_FALLBACK_*), si está completo y habilitado. */
    public static function fallbackAi(): ?AiEndpoint
    {
        return self::envEndpoint('fallback')['endpoint'];
    }

    public const ENV_AI_MISSING = 'missing';
    public const ENV_AI_NOT_ENABLED = 'not_enabled';

    /**
     * Endpoint del .env para un rol (primary | fallback).
     *
     * Solo se usa si está completo (name, base_url, api_key, model) y si
     * `name` es un proveedor HABILITADO del catálogo (ai.providers) cuyo
     * base_url coincide con el configurado. Si no, queda deshabilitado:
     * nunca se reemplaza por otro proveedor.
     *
     * @return array{endpoint: ?AiEndpoint, reason: ?string, name: string}
     */
    public static function envEndpoint(string $role): array
    {
        $config = (array) config("ai.agent.{$role}", []);
        $name = (string) ($config['name'] ?? '');

        if (blank($config['api_key'] ?? null) || blank($config['model'] ?? null) || blank($config['base_url'] ?? null) || $name === '') {
            return ['endpoint' => null, 'reason' => self::ENV_AI_MISSING, 'name' => $name];
        }

        $catalog = self::aiProviders()[$name] ?? null;

        if (!$catalog || rtrim((string) $catalog['base_url'], '/') !== rtrim((string) $config['base_url'], '/')) {
            return ['endpoint' => null, 'reason' => self::ENV_AI_NOT_ENABLED, 'name' => $name];
        }

        return [
            'endpoint' => self::endpoint($name, (string) $config['base_url'], (string) $config['api_key'], (string) $config['model'], self::SOURCE_ENV, (int) ($config['timeout'] ?? 25)),
            'reason' => null,
            'name' => $name,
        ];
    }

    /** Arma un endpoint para un proveedor del catálogo (validación antes de guardar). */
    public static function endpoint(string $provider, string $baseUrl, string $apiKey, string $model, string $source, ?int $timeout = null): AiEndpoint
    {
        return new AiEndpoint(
            provider: $provider,
            baseUrl: $baseUrl,
            apiKey: $apiKey,
            model: $model,
            timeout: $timeout ?? (int) config('ai.agent.primary.timeout', 25),
            source: $source,
        );
    }

    /**
     * Instrucciones de pago de la suscripción (precio y medios) que el bot
     * envía tras registrar un taller. Las escribe el superadmin en el panel;
     * null si no están configuradas (no hay valor por defecto).
     */
    public static function workshopPaymentInstructions(): ?string
    {
        $text = trim((string) WhatsAppPlatformSetting::current()->workshop_payment_instructions);

        return $text === '' ? null : $text;
    }

    /**
     * API key de OpenAI para transcribir audio (Whisper solo existe en
     * OpenAI). Nunca se envía a OpenAI la key de otro proveedor: si el
     * primario efectivo no es OpenAI se usa el primario del .env cuando
     * este sí lo es; si no hay ninguna, no hay transcripción.
     */
    public static function transcriptionApiKey(): ?string
    {
        foreach ([self::aiPrimary(), self::envAi()] as $endpoint) {
            if ($endpoint && $endpoint->provider === 'openai') {
                return $endpoint->apiKey;
            }
        }

        return null;
    }

    // ── Estado de conexión ─────────────────────────────────────────────

    /**
     * Estado de la configuración de WhatsApp ACTIVA según la última prueba
     * externa. Solo es CONNECTED si esa prueba fue exitosa con exactamente
     * las credenciales activas (huella); cualquier cambio la invalida.
     *
     * @return array{state: string, kind: ?string, checked_at: ?\DateTimeInterface}
     */
    public static function whatsappConnection(): array
    {
        $settings = WhatsAppPlatformSetting::current();
        $active = self::whatsapp();

        return self::connection(
            $settings->wa_check_status,
            $settings->wa_checked_at,
            $settings->wa_check_fingerprint,
            $active->isComplete() ? self::whatsappFingerprint($active) : null,
        );
    }

    /** @return array{state: string, kind: ?string, checked_at: ?\DateTimeInterface} */
    public static function aiConnection(): array
    {
        $settings = WhatsAppPlatformSetting::current();
        $primary = self::aiPrimary();

        return self::connection(
            $settings->ai_check_status,
            $settings->ai_checked_at,
            $settings->ai_check_fingerprint,
            $primary ? self::aiFingerprint($primary) : null,
        );
    }

    public static function recordWhatsAppCheck(WhatsAppCredentials $credentials, CheckResult $result): void
    {
        WhatsAppPlatformSetting::current()->update([
            'wa_check_status' => $result->kind,
            'wa_checked_at' => now(),
            'wa_check_fingerprint' => self::whatsappFingerprint($credentials),
        ]);
    }

    public static function recordAiCheck(AiEndpoint $endpoint, CheckResult $result): void
    {
        WhatsAppPlatformSetting::current()->update([
            'ai_check_status' => $result->kind,
            'ai_checked_at' => now(),
            'ai_check_fingerprint' => self::aiFingerprint($endpoint),
        ]);
    }

    /** HMAC (APP_KEY) de las credenciales: identifica sin revelar. */
    public static function whatsappFingerprint(WhatsAppCredentials $credentials): string
    {
        return self::fingerprint(['wa', $credentials->phoneNumberId, $credentials->accessToken, Phone::normalize($credentials->displayPhone)]);
    }

    public static function aiFingerprint(AiEndpoint $endpoint): string
    {
        return self::fingerprint(['ai', $endpoint->provider, $endpoint->baseUrl, $endpoint->model, $endpoint->apiKey]);
    }

    // ── Volver al .env ─────────────────────────────────────────────────

    /**
     * Borra del panel SOLO el bloque de WhatsApp (y su estado de prueba);
     * la IA no se toca y el .env tampoco. Devuelve los campos que tenían valor.
     *
     * @return list<string>
     */
    public static function resetWhatsApp(): array
    {
        return self::clear(self::WHATSAPP_FIELDS, ['wa_check_status', 'wa_checked_at', 'wa_check_fingerprint']);
    }

    /** @return list<string> */
    public static function resetAi(): array
    {
        return self::clear(self::AI_FIELDS, ['ai_check_status', 'ai_checked_at', 'ai_check_fingerprint']);
    }

    /** ¿El panel tiene algún valor propio en el bloque? */
    public static function panelHas(array $fields): bool
    {
        $settings = WhatsAppPlatformSetting::current();

        foreach ($fields as $field) {
            if (filled($settings->getRawOriginal($field))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function clear(array $fields, array $statusFields): array
    {
        $settings = WhatsAppPlatformSetting::current();
        $hadValue = array_values(array_filter(
            $fields,
            fn (string $field) => filled($settings->getRawOriginal($field)),
        ));

        $settings->update(array_fill_keys([...$fields, ...$statusFields], null));

        return $hadValue;
    }

    private static function connection(?string $status, ?\DateTimeInterface $checkedAt, ?string $fingerprint, ?string $current): array
    {
        if ($status === null || $current === null || !hash_equals((string) $fingerprint, $current)) {
            return ['state' => self::UNVERIFIED, 'kind' => null, 'checked_at' => null];
        }

        $state = match ($status) {
            CheckResult::OK => self::CONNECTED,
            CheckResult::AUTH, CheckResult::CONFIG => self::FAILED,
            default => self::UNVERIFIED,
        };

        return ['state' => $state, 'kind' => $status, 'checked_at' => $checkedAt];
    }

    private static function fingerprint(array $parts): string
    {
        return hash_hmac('sha256', implode("\0", $parts), (string) config('app.key'));
    }

    /**
     * Quita de un texto externo (mensajes de error de Meta o del proveedor
     * de IA) cualquier secreto conocido: los del panel, los del .env y los
     * adicionales indicados. Defensa en profundidad para notificaciones.
     */
    public static function redact(string $text, string ...$extraSecrets): string
    {
        $settings = WhatsAppPlatformSetting::current();
        $secrets = array_filter([
            ...$extraSecrets,
            self::secret($settings, 'wa_access_token'),
            self::secret($settings, 'ai_api_key'),
            config('services.whatsapp.access_token'),
            config('services.whatsapp.app_secret'),
            config('services.whatsapp.verify_token'),
            config('ai.agent.primary.api_key'),
            config('ai.agent.fallback.api_key'),
        ], fn ($secret) => is_string($secret) && strlen($secret) >= 6);

        return $secrets === [] ? $text : str_replace(array_values($secrets), '[redacted]', $text);
    }

    /**
     * Lee un secreto cifrado sin romper la operación si no se puede
     * descifrar (p. ej. APP_KEY rotada): se trata como vacío y se cae al .env.
     */
    private static function secret(WhatsAppPlatformSetting $settings, string $field): ?string
    {
        try {
            return $settings->{$field};
        } catch (DecryptException) {
            Log::error('PLATFORM_SECRET_UNREADABLE', ['field' => $field]);

            return null;
        }
    }
}
