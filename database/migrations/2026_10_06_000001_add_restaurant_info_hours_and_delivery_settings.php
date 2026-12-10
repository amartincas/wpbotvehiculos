<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contexto operativo del restaurante (consumido por la IA en Fase 4):
 * información pública, horarios y reglas básicas de delivery.
 *
 * Se reutilizan los campos existentes: name, delivery_fee y la cobertura por
 * bounding box (store_bound_*). `opening_hours` es JSON (sin tabla aparte):
 *   {"mon": [{"open": "11:00", "close": "15:00"}, {"open": "18:00", "close": "22:00"}],
 *    "tue": [], ...}
 * Día ausente o vacío = cerrado. opening_hours NULL = sin horario configurado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->text('description')->nullable()->after('name');
            $table->string('address')->nullable()->after('description');
            $table->string('public_phone', 30)->nullable()->after('address');
            $table->string('timezone', 64)->default('America/Bogota')->after('public_phone');
            $table->json('opening_hours')->nullable()->after('timezone');

            // El flujo actual solo atiende domicilios: los restaurantes
            // existentes siguen aceptándolos.
            $table->boolean('accepts_delivery')->default(true)->after('delivery_fee');
            $table->decimal('min_order_amount', 12, 2)->nullable()->after('accepts_delivery');
            $table->unsignedSmallInteger('prep_time_minutes')->nullable()->after('min_order_amount');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn([
                'description',
                'address',
                'public_phone',
                'timezone',
                'opening_hours',
                'accepts_delivery',
                'min_order_amount',
                'prep_time_minutes',
            ]);
        });
    }
};
