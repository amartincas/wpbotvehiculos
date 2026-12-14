<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos al responsable del taller (activación, comprobante rechazado) con
 * su estado de entrega: intentos, último error y mensaje enviado.
 * dedupe_key único = un aviso por hecho (idempotencia).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registrant_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->string('kind', 40);
            $table->string('dedupe_key', 100)->unique();
            $table->json('payload');
            $table->string('status', 20)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('outcome', 40)->nullable();
            $table->string('last_error', 255)->nullable();
            $table->foreignId('whatsapp_message_id')->nullable()->constrained('whatsapp_messages')->nullOnDelete();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registrant_notifications');
    }
};
