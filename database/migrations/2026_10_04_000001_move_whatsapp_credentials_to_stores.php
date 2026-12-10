<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Modelo SaaS: cada restaurante tiene su propio número de WhatsApp.
 *
 * Revierte la centralización de 2026_07_02_000002: las credenciales del
 * número vuelven a `stores` (una fila por restaurante) y salen de
 * `whatsapp_platform_settings`, que queda solo con la configuración de IA.
 * verify_token / app_secret / app_id / graph_version pasan a config
 * (services.whatsapp) porque son de la Meta App, no de un número.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->string('wa_phone_number_id')->nullable()->unique()->after('store_order_template_lang');
            $table->string('wa_business_account_id')->nullable()->after('wa_phone_number_id');
            $table->text('wa_access_token')->nullable()->after('wa_business_account_id');
            $table->string('wa_display_phone', 20)->nullable()->after('wa_access_token');
            $table->timestamp('wa_connected_at')->nullable()->after('wa_display_phone');
        });

        $this->copyPlatformCredentialsToStore();

        // Se eliminan solo las columnas ya copiadas a `stores`.
        // `wa_verify_token` se CONSERVA (sin uso en código): su destino es
        // META_VERIFY_TOKEN en .env, que una migración no puede escribir.
        // Borrarlo aquí perdería el valor configurado en Meta. Se elimina en
        // una migración posterior, una vez trasladado manualmente.
        Schema::table('whatsapp_platform_settings', function (Blueprint $table) {
            $table->dropColumn([
                'wa_access_token',
                'wa_phone_number_id',
                'wa_business_account_id',
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_platform_settings', function (Blueprint $table) {
            $table->text('wa_access_token')->nullable();
            $table->string('wa_phone_number_id')->nullable();
            $table->string('wa_business_account_id')->nullable();
        });

        $store = DB::table('stores')->whereNotNull('wa_phone_number_id')->orderBy('id')->first();

        if ($store) {
            DB::table('whatsapp_platform_settings')->updateOrInsert(['id' => 1], [
                'wa_access_token' => $store->wa_access_token,
                'wa_phone_number_id' => $store->wa_phone_number_id,
                'wa_business_account_id' => $store->wa_business_account_id,
                'updated_at' => now(),
            ]);
        }

        Schema::table('stores', function (Blueprint $table) {
            $table->dropUnique(['wa_phone_number_id']);
            $table->dropColumn([
                'wa_phone_number_id',
                'wa_business_account_id',
                'wa_access_token',
                'wa_display_phone',
                'wa_connected_at',
            ]);
        });
    }

    /**
     * El número compartido existente se asigna a UN restaurante (el activo
     * más antiguo, mismo criterio que usó 2026_07_02_000002 en sentido
     * inverso). El token se copia tal cual: ambas columnas usan el cast
     * `encrypted` con la misma APP_KEY. El verify token no se mueve: queda
     * en whatsapp_platform_settings.wa_verify_token hasta pasarlo a
     * META_VERIFY_TOKEN.
     */
    private function copyPlatformCredentialsToStore(): void
    {
        $settings = DB::table('whatsapp_platform_settings')->where('id', 1)->first();

        if (!$settings || empty($settings->wa_phone_number_id)) {
            return;
        }

        $target = DB::table('stores')->where('status', 'active')->orderBy('id')->first()
            ?? DB::table('stores')->orderBy('id')->first();

        if (!$target) {
            Log::warning('WA credential migration: hay credenciales de plataforma pero ningún store; se descartan.');
            return;
        }

        DB::table('stores')->where('id', $target->id)->update([
            'wa_phone_number_id' => $settings->wa_phone_number_id,
            'wa_business_account_id' => $settings->wa_business_account_id,
            'wa_access_token' => $settings->wa_access_token,
            'wa_connected_at' => now(),
        ]);

        Log::warning('WA credential migration: número compartido asignado a un único store. Los demás stores quedan sin WhatsApp hasta conectar su propio número.', [
            'store_id' => $target->id,
            'store_name' => $target->name,
            'phone_number_id' => $settings->wa_phone_number_id,
            'verify_token_pending' => 'Copiar whatsapp_platform_settings.wa_verify_token (cifrado) a META_VERIFY_TOKEN',
        ]);
    }
};
