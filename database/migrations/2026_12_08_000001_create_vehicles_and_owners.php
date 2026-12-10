<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vehículo GLOBAL (no pertenece a un taller), identificado por placa
 * normalizada. La propiedad declarada se guarda por periodos: un cambio de
 * propietario cierra el periodo anterior, nunca lo sobrescribe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->string('plate', 10)->unique();
            $table->string('brand', 50)->nullable();
            $table->string('model', 60)->nullable();
            $table->unsignedSmallInteger('year')->nullable();
            $table->timestamps();
        });

        Schema::create('vehicle_owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->foreignId('contact_id')->constrained()->restrictOnDelete();
            // Taller que declaró la relación (no concede acceso a historiales).
            $table->foreignId('declared_by_store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->string('source', 30);
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['vehicle_id', 'ended_at']);
            $table->index('contact_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle_owners');
        Schema::dropIfExists('vehicles');
    }
};
