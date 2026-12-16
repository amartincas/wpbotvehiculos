<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M2b — estado de la orden, fase de CIERRE (despliegue B, etapa 2).
 *
 * Solo se ejecuta cuando ya no queda código anterior a la etapa 2 en marcha
 * (ese código inserta órdenes sin status y, tras este ALTER, fallaría).
 *
 * 1. Regla histórica: finalized_at = created_at en las 'finalized' sin fecha
 *    (las que el código anterior creó entre M2a y M2b con el DEFAULT transitorio).
 * 2. Comprobaciones; si alguna falla, excepción y NO se aplica el ALTER.
 * 3. Un único ALTER (MariaDB/MySQL), ALGORITHM=COPY y LOCK=SHARED: mientras
 *    dura, las escrituras concurrentes esperan y se aplican después contra la
 *    tabla ya cerrada. Si una escritura entre el paso 1 y el ALTER dejó una
 *    fila incoherente, el ALTER falla entero (la tabla queda como en M2a) y la
 *    migración se puede volver a ejecutar.
 *    - status NOT NULL, SIN default;
 *    - CHECK status ∈ {open, finalized};
 *    - CHECK open ⇔ finalized_at NULL;
 *    - índice (store_id, status, vehicle_id).
 *
 * SQLite (pruebas): mismo relleno y comprobaciones; NOT NULL sin default e
 * índice con el schema builder. SQLite no permite añadir CHECK a una tabla
 * existente: ahí la coherencia la garantiza el modelo WorkOrder.
 */
return new class extends Migration
{
    public const STATUS_CHECK = 'wo_status_valid';
    public const FINALIZED_CHECK = 'wo_status_finalized_at';
    public const INDEX = 'wo_store_status_vehicle_idx';

    public function up(): void
    {
        DB::table('work_orders')
            ->where('status', 'finalized')
            ->whereNull('finalized_at')
            ->update(['finalized_at' => DB::raw('created_at')]);

        $this->assertConsistent();

        if ($this->isMysqlFamily()) {
            $this->closeTable();

            return;
        }

        Schema::table('work_orders', function (Blueprint $table) {
            $table->string('status', 20)->change();
            $table->index(['store_id', 'status', 'vehicle_id'], self::INDEX);
        });
    }

    public function down(): void
    {
        if ($this->isMysqlFamily()) {
            DB::statement('ALTER TABLE work_orders'
                . ' DROP CONSTRAINT ' . self::STATUS_CHECK . ','
                . ' DROP CONSTRAINT ' . self::FINALIZED_CHECK . ','
                . ' DROP INDEX ' . self::INDEX . ','
                . " MODIFY status VARCHAR(20) NULL DEFAULT 'finalized'");

            return;
        }

        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropIndex(self::INDEX);
            $table->string('status', 20)->nullable()->default('finalized')->change();
        });
    }

    /** @throws RuntimeException con el detalle; no toca el esquema */
    public function assertConsistent(): void
    {
        $problems = array_filter([
            'status NULL' => DB::table('work_orders')->whereNull('status')->count(),
            "status fuera de ('open','finalized')" => DB::table('work_orders')->whereNotNull('status')->whereNotIn('status', ['open', 'finalized'])->count(),
            'finalized sin finalized_at' => DB::table('work_orders')->where('status', 'finalized')->whereNull('finalized_at')->count(),
            'open con finalized_at' => DB::table('work_orders')->where('status', 'open')->whereNotNull('finalized_at')->count(),
        ]);

        if ($problems !== []) {
            $detail = implode(', ', array_map(fn ($n, $what) => "{$what}: {$n}", $problems, array_keys($problems)));

            throw new RuntimeException("M2b abortada sin cambios en el esquema. Órdenes incoherentes — {$detail}.");
        }
    }

    /** El ALTER único de MariaDB/MySQL (público para las pruebas de atomicidad). */
    public function closeTable(): void
    {
        DB::statement('ALTER TABLE work_orders'
            . ' MODIFY status VARCHAR(20) NOT NULL,'
            . ' ADD CONSTRAINT ' . self::STATUS_CHECK . " CHECK (status IN ('open', 'finalized')),"
            . ' ADD CONSTRAINT ' . self::FINALIZED_CHECK . " CHECK ((status = 'open' AND finalized_at IS NULL) OR (status = 'finalized' AND finalized_at IS NOT NULL)),"
            . ' ADD INDEX ' . self::INDEX . ' (store_id, status, vehicle_id),'
            . ' ALGORITHM=COPY, LOCK=SHARED');
    }

    private function isMysqlFamily(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
