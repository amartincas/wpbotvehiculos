<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M5: eventos administrativos de talleres, pagos y suscripciones. Solo
 * inserción: el modelo impide actualizar o borrar, y la FK restringe borrar
 * un taller con historial.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id');
            $table->string('action', 40);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 30);
            $table->dateTime('created_at');

            $table->index(['store_id', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_audit_events');
    }
};
