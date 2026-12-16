<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 3 — propuestas de cambios sobre órdenes ABIERTAS.
 *
 * Se reutiliza work_order_drafts (propuesta versionada, con vencimiento y
 * decisión explícita) en lugar de crear otra tabla:
 * - kind: open (propuesta de abrir una orden nueva, lo que ya existía) |
 *   amend (cambios sobre la orden work_order_id).
 * - base_revision: revisión de la orden sobre la que se armó la vista
 *   previa de cambios; confirmar exige que siga siendo la vigente.
 *
 * Solo agrega columnas con valor por defecto: las filas existentes quedan
 * como kind = open y el código anterior sigue insertando sin indicarlo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_order_drafts', function (Blueprint $table) {
            $table->string('kind', 10)->default('open')->after('channel');
            $table->unsignedInteger('base_revision')->nullable()->after('version');
        });
    }

    public function down(): void
    {
        Schema::table('work_order_drafts', function (Blueprint $table) {
            $table->dropColumn(['kind', 'base_revision']);
        });
    }
};
