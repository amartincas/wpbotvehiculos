<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credenciales del número CENTRAL de WhatsApp administrables desde el panel
 * (Configuración Plataforma), con fallback al .env cuando están vacías.
 *
 * - wa_access_token se guarda cifrado (cast `encrypted` del modelo).
 * - META_APP_SECRET y META_VERIFY_TOKEN siguen en el .env: protegen el
 *   webhook y no se administran desde el panel.
 * - Las columnas nacen vacías: hasta que el superusuario guarde desde el
 *   panel, la aplicación sigue usando el .env (sin cambio de comportamiento).
 *
 * platform_setting_audits registra QUIÉN cambió QUÉ campos y cuándo, nunca
 * los valores.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_platform_settings', function (Blueprint $table) {
            $table->string('wa_phone_number_id')->nullable();
            $table->string('wa_business_account_id')->nullable();
            $table->text('wa_access_token')->nullable();
            $table->string('wa_display_phone', 20)->nullable();

            // Último resultado de la prueba externa (Meta / proveedor de IA).
            // Solo cuenta como "conectado" si la huella (HMAC de las
            // credenciales probadas) coincide con la configuración activa.
            $table->string('wa_check_status', 20)->nullable();
            $table->timestamp('wa_checked_at')->nullable();
            $table->string('wa_check_fingerprint', 64)->nullable();
            $table->string('ai_check_status', 20)->nullable();
            $table->timestamp('ai_checked_at')->nullable();
            $table->string('ai_check_fingerprint', 64)->nullable();
        });

        Schema::create('platform_setting_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('section', 20);
            $table->string('action', 20)->default('updated');
            $table->json('changed_fields');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_setting_audits');

        Schema::table('whatsapp_platform_settings', function (Blueprint $table) {
            $table->dropColumn([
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
            ]);
        });
    }
};
