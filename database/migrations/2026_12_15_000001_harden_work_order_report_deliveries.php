<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Etapa 1 — envío robusto del informe (M1).
 *
 * Cada entrega guarda la instantánea EXACTA de lo que se envía a Meta:
 * - request_body: cuerpo HTTP serializado una sola vez (LONGTEXT, nunca JSON:
 *   ni Laravel ni MariaDB lo vuelven a serializar) y content_sha256 sobre
 *   esos mismos bytes; sender_phone_number_id arma el endpoint.
 * - kind (first | retry | resend) y request_key (idempotencia por acción).
 * - authorized_at (T1: el job tomó la entrega), attempted_at (T2: punto sin
 *   retorno, se guarda ANTES de la llamada HTTP) y responded_at.
 * - report_authorization_id: declaración vigente al solicitar.
 *
 * Las entregas existentes quedan como kind = first, sin instantánea.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_order_report_deliveries', function (Blueprint $table) {
            $table->string('kind', 10)->default('first')->after('order_revision');
            $table->string('request_key', 100)->nullable()->unique()->after('kind');
            $table->string('message_type', 10)->nullable()->after('channel');
            $table->string('template_language', 20)->nullable()->after('template_name');
            $table->string('sender_phone_number_id', 64)->nullable()->after('template_language');
            $table->longText('request_body')->nullable()->after('sender_phone_number_id');
            $table->char('content_sha256', 64)->nullable()->after('request_body');
            $table->longText('report_text')->nullable()->after('content_sha256');
            $table->foreignId('report_authorization_id')->nullable()->after('report_text')
                ->constrained('work_order_report_authorizations', indexName: 'wo_report_deliveries_authorization_fk')->nullOnDelete();
            $table->boolean('acknowledged_unknown')->default(false)->after('report_authorization_id');
            $table->string('error_code', 40)->nullable()->after('error');
            $table->timestamp('authorized_at')->nullable()->after('attempted_at');
            $table->timestamp('responded_at')->nullable()->after('authorized_at');

            $table->index(['work_order_id', 'order_revision', 'recipient_phone', 'status'], 'wo_report_deliveries_current_idx');
        });
    }

    public function down(): void
    {
        Schema::table('work_order_report_deliveries', function (Blueprint $table) {
            $table->dropIndex('wo_report_deliveries_current_idx');
            // La FK se creó con nombre propio en up(): en MariaDB/MySQL se
            // elimina por ese nombre. SQLite (pruebas) no admite eliminarla
            // por nombre: ahí se indica la columna.
            $table->dropForeign(Schema::getConnection()->getDriverName() === 'sqlite'
                ? ['report_authorization_id']
                : 'wo_report_deliveries_authorization_fk');
            $table->dropUnique(['request_key']);
            $table->dropColumn([
                'report_authorization_id', 'kind', 'request_key', 'message_type', 'template_language', 'sender_phone_number_id',
                'request_body', 'content_sha256', 'report_text', 'acknowledged_unknown', 'error_code',
                'authorized_at', 'responded_at',
            ]);
        });
    }
};
