<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Configuración global de IA de la plataforma.
 *
 * Las credenciales de WhatsApp ya NO viven aquí: cada número pertenece a un
 * restaurante (columnas wa_* de `stores`) y la configuración de la Meta App
 * (verify_token, app_secret, app_id, graph_version) está en
 * config('services.whatsapp').
 */
#[Fillable([
    'ai_provider',
    'ai_model',
    'ai_api_key',
])]
class WhatsAppPlatformSetting extends Model
{
    protected $table = 'whatsapp_platform_settings';

    protected static ?self $cached = null;

    protected function casts(): array
    {
        return [
            'ai_provider' => 'string',
            'ai_api_key' => 'encrypted',
        ];
    }

    /**
     * The single global row (id=1) holding platform-wide AI settings.
     * Memoized per-request (not a shared cache store) to avoid re-querying on
     * every access without the pitfalls of serializing an Eloquent model
     * through a cross-process cache.
     */
    public static function current(): self
    {
        return static::$cached ??= static::firstOrCreate(['id' => 1]);
    }

    protected static function booted(): void
    {
        static::saved(fn () => static::$cached = null);
    }
}
