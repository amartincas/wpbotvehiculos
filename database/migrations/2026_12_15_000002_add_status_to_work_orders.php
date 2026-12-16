<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M2a — estado de la orden, fase de AMPLIACIÓN (despliegue A).
 *
 * Ningún código usa todavía la columna. El DEFAULT 'finalized' es
 * TRANSITORIO: mientras siga corriendo código anterior, sus inserciones (que
 * no mencionan status) quedan 'finalized', que es correcto porque ese código
 * solo crea órdenes completas; así no puede aparecer un NULL nuevo.
 *
 * M2b (2026_12_15_000003, etapa 2) rellena finalized_at pendiente, comprueba que no queden NULL
 * ni incoherencias y, en un solo ALTER, deja status NOT NULL SIN default con
 * los CHECK de estado y de fecha de finalización.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->string('status', 20)->nullable()->default('finalized')->after('report_status');
            $table->timestamp('finalized_at')->nullable()->after('status');
            $table->foreignId('finalized_by_store_manager_id')->nullable()->after('finalized_at')
                ->constrained('store_managers', indexName: 'wo_finalized_by_manager_fk')->nullOnDelete();
            $table->foreignId('finalized_by_user_id')->nullable()->after('finalized_by_store_manager_id')
                ->constrained('users', indexName: 'wo_finalized_by_user_fk')->nullOnDelete();
        });

        // Órdenes históricas: finalizadas, con la fecha de creación como fecha de finalización.
        DB::table('work_orders')->whereNull('status')->update(['status' => 'finalized']);
        DB::table('work_orders')->where('status', 'finalized')->whereNull('finalized_at')->update(['finalized_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        // Las FK se crearon con nombre propio en up(): en MariaDB/MySQL se
        // eliminan por ese nombre. SQLite (pruebas) no admite eliminarlas por
        // nombre: ahí se indica la columna.
        $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        Schema::table('work_orders', function (Blueprint $table) use ($sqlite) {
            $table->dropForeign($sqlite ? ['finalized_by_user_id'] : 'wo_finalized_by_user_fk');
            $table->dropForeign($sqlite ? ['finalized_by_store_manager_id'] : 'wo_finalized_by_manager_fk');
            $table->dropColumn(['finalized_by_user_id', 'finalized_by_store_manager_id', 'status', 'finalized_at']);
        });
    }
};
