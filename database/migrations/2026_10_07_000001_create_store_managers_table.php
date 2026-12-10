<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Encargados del restaurante: contactos de WhatsApp PERSONALES que reciben
 * los pedidos y los operan escribiendo al número del negocio. No tienen
 * credenciales de Meta (los mensajes salen por el número del restaurante).
 *
 * Reemplaza a `stores.store_whatsapp` (un solo número, sin identidad). El
 * valor existente se copia como primer encargado; la columna se conserva
 * sin uso para no perder datos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_managers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100)->nullable();
            $table->string('phone', 20);
            $table->boolean('is_active')->default(true);
            // Último mensaje recibido del encargado: decide si estamos dentro
            // de la ventana de 24 h de WhatsApp (texto libre) o hace falta plantilla.
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'phone']);
        });

        DB::table('stores')->whereNotNull('store_whatsapp')->where('store_whatsapp', '!=', '')->orderBy('id')
            ->each(function ($store) {
                if ($store->store_whatsapp === $store->wa_display_phone) {
                    Log::warning('store_managers: store_whatsapp igual al número del negocio, no se migra', ['store_id' => $store->id]);
                    return;
                }

                DB::table('store_managers')->insert([
                    'store_id' => $store->id,
                    'name' => 'Encargado',
                    'phone' => $store->store_whatsapp,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_managers');
    }
};
