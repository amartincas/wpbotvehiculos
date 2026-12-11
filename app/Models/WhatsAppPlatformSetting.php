<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * Configuración central de la plataforma administrada desde el panel
 * (Configuración Plataforma): número central de WhatsApp e IA.
 *
 * No leer estas columnas directamente para operar: la fuente efectiva
 * (panel con fallback al .env) la resuelve App\Services\Platform\PlatformSettings.
 *
 * META_APP_SECRET y META_VERIFY_TOKEN (webhook) viven solo en el .env.
 */
#[Fillable([
    'ai_provider',
    'ai_model',
    'ai_api_key',
    'wa_phone_number_id',
    'wa_business_account_id',
    'wa_access_token',
    'wa_display_phone',
    'wa_check_status',
    'wa_checked_at',
    'wa_check_fingerprint',
    'ai_check_status',
    'ai_checked_at',
    'ai_check_fingerprint',
])]
#[Hidden(['ai_api_key', 'wa_access_token', 'wa_verify_token', 'wa_check_fingerprint', 'ai_check_fingerprint'])]
class WhatsAppPlatformSetting extends Model
{
    protected $table = 'whatsapp_platform_settings';

    protected static ?self $cached = null;

    protected function casts(): array
    {
        return [
            'ai_provider' => 'string',
            'ai_api_key' => 'encrypted',
            'wa_access_token' => 'encrypted',
            'wa_checked_at' => 'datetime',
            'ai_checked_at' => 'datetime',
        ];
    }

    /**
     * La fila global única (id=1).
     *
     * Memoizada por proceso. En HTTP cada request es un proceso nuevo; en
     * los workers de cola se limpia antes de cada job (AppServiceProvider,
     * Queue::before) para que un cambio guardado desde el panel se aplique
     * en el siguiente job sin reiniciar el worker.
     */
    public static function current(): self
    {
        return static::$cached ??= static::firstOrCreate(['id' => 1]);
    }

    public static function flushCache(): void
    {
        static::$cached = null;
    }

    protected static function booted(): void
    {
        static::saved(fn () => static::flushCache());
    }
}
