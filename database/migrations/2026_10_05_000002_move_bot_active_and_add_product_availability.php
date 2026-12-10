<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1. `bot_active` pasa de `leads` a `conversations`: controlar el bot no es
 *    un pedido. Se copia el estado actual (un bot apagado en cualquier lead
 *    del cliente apaga su conversación). La columna `leads.bot_active` se
 *    conserva sin uso para no perder datos.
 *
 * 2. `products.is_available`: disponibilidad comercial, independiente del
 *    stock. Todos los productos existentes quedan disponibles: el stock nunca
 *    se gestionó como inventario real (el formulario lo crea en 0 por defecto)
 *    y bloquear por stock dejaría sin vender productos que hoy se venden.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->boolean('bot_active')->default(true)->after('customer_phone');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_available')->default(true)->after('stock');
        });

        $this->copyBotActiveToConversations();
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('is_available');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('bot_active');
        });
    }

    private function copyBotActiveToConversations(): void
    {
        $disabled = DB::table('leads')
            ->where('bot_active', false)
            ->select('store_id', 'customer_phone')
            ->distinct()
            ->get();

        foreach ($disabled as $row) {
            $exists = DB::table('conversations')
                ->where('store_id', $row->store_id)
                ->where('customer_phone', $row->customer_phone)
                ->exists();

            if ($exists) {
                DB::table('conversations')
                    ->where('store_id', $row->store_id)
                    ->where('customer_phone', $row->customer_phone)
                    ->update(['bot_active' => false]);
            } else {
                DB::table('conversations')->insert([
                    'store_id' => $row->store_id,
                    'customer_phone' => $row->customer_phone,
                    'bot_active' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }
};
