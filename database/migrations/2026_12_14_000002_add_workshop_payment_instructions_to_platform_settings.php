<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M9: instrucciones de pago de la suscripción para talleres (precio y
 * medios), escritas por el superadmin en Configuración de la plataforma. El
 * bot las envía tras confirmar un registro. NULL = sin configurar (el bot no
 * menciona precios ni pide comprobante).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_platform_settings', function (Blueprint $table) {
            $table->text('workshop_payment_instructions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_platform_settings', function (Blueprint $table) {
            $table->dropColumn('workshop_payment_instructions');
        });
    }
};
