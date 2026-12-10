<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Conversaciones y mensajes por CONTEXTO (número central):
 * - context_type: workshop | owner | guest.
 * - context_key: 'store:{id}' | 'owner' | 'guest'. Clave no nula para que el
 *   índice único (customer_phone, context_key) funcione igual en MySQL y
 *   SQLite (store_id NULL no es comparable en un índice único).
 * - store_id pasa a ser opcional: propietarios y contactos sin registro no
 *   pertenecen a un taller.
 *
 * Datos existentes: cada fila con store_id se asigna al contexto del taller.
 * Si hay conversaciones duplicadas (mismo store y teléfono) la migración se
 * detiene sin modificar nada: deben resolverse manualmente.
 */
return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('conversations')
            ->select('store_id', 'customer_phone')
            ->groupBy('store_id', 'customer_phone')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        if ($duplicates > 0) {
            throw new RuntimeException("Hay {$duplicates} conversaciones duplicadas (store_id, customer_phone): resuélvelas antes de migrar.");
        }

        Schema::table('conversations', function (Blueprint $table) {
            $table->string('context_type', 20)->default('workshop')->after('store_id');
            $table->string('context_key', 40)->nullable()->after('context_type');
        });

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->string('context_type', 20)->nullable()->after('store_id');
            $table->string('context_key', 40)->nullable()->after('context_type');
        });

        foreach (['conversations', 'whatsapp_messages'] as $tableName) {
            DB::table($tableName)->whereNotNull('store_id')->select('store_id')->distinct()->orderBy('store_id')
                ->pluck('store_id')
                ->each(fn ($storeId) => DB::table($tableName)->where('store_id', $storeId)->update([
                    'context_type' => 'workshop',
                    'context_key' => "store:{$storeId}",
                ]));
        }

        Schema::table('conversations', function (Blueprint $table) {
            // Sin valor por defecto: cada conversación nueva declara su contexto.
            $table->string('context_type', 20)->change();
            $table->string('context_key', 40)->change();
            $table->unsignedBigInteger('store_id')->nullable()->change();
            $table->unique(['customer_phone', 'context_key']);
        });

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->unsignedBigInteger('store_id')->nullable()->change();
            $table->index(['customer_phone', 'context_key']);
        });
    }

    public function down(): void
    {
        foreach (['conversations', 'whatsapp_messages'] as $tableName) {
            if (DB::table($tableName)->whereNull('store_id')->exists()) {
                throw new RuntimeException("{$tableName} tiene filas sin taller (propietario/sin registro): no se puede revertir sin perder datos.");
            }
        }

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropIndex(['customer_phone', 'context_key']);
            $table->dropColumn(['context_type', 'context_key']);
            $table->unsignedBigInteger('store_id')->nullable(false)->change();
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropUnique(['customer_phone', 'context_key']);
            $table->dropColumn(['context_type', 'context_key']);
            $table->unsignedBigInteger('store_id')->nullable(false)->change();
        });
    }
};
