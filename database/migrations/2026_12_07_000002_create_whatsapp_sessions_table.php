<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estado de la sesión de WhatsApp por teléfono, separado de la identidad
 * (contacts) y de las conversaciones:
 * - contexto activo elegido (clave validada en backend en cada mensaje),
 * - mensajes en espera mientras se elige contexto,
 * - último mensaje entrante (ventana de 24 h del número central).
 * No es fuente de verdad de roles ni permisos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20)->unique();
            $table->string('active_context_key', 40)->nullable();
            $table->timestamp('context_expires_at')->nullable();
            $table->json('pending_messages')->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_sessions');
    }
};
