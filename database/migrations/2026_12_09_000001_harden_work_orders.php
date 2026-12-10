<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Endurecimiento de órdenes de trabajo:
 * - work_order_drafts: propuesta previa a la aprobación (no es una orden).
 * - work_order_report_authorizations: DECLARACIÓN del taller de que el
 *   cliente autorizó recibir el informe (no es un consentimiento otorgado
 *   por el cliente; esos siguen en contact_consents).
 * - work_order_revisions: historial de correcciones (quién, cuándo, qué).
 * - work_orders.revision y deliveries.order_revision: un informe ya enviado
 *   no se repite para la misma versión de la orden.
 * - Se retira report_consent_id y la evidencia de taller en
 *   contact_consents (la declaración del taller ya no se guarda como
 *   consentimiento del cliente). Tablas de la etapa 7, sin datos en uso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_order_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_manager_id')->nullable()->constrained('store_managers')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('channel', 20);
            // collecting | proposed | approved | rejected | expired
            $table->string('status', 20);
            $table->unsignedInteger('version')->default(0);
            $table->json('data');
            $table->char('data_hash', 64)->nullable();
            $table->string('last_source_reference', 191)->nullable();
            $table->foreignId('work_order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['store_id', 'store_manager_id', 'status']);
        });

        Schema::create('work_order_report_authorizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->string('customer_phone', 20);
            $table->foreignId('declared_by_store_manager_id')->nullable()->constrained('store_managers', indexName: 'wo_report_auth_manager_fk')->nullOnDelete();
            $table->foreignId('declared_by_user_id')->nullable()->constrained('users', indexName: 'wo_report_auth_user_fk')->nullOnDelete();
            $table->string('channel', 20); // whatsapp | panel
            $table->string('evidence_type', 30); // whatsapp_button | panel_action
            $table->string('evidence_reference', 191)->nullable(); // WAMID del botón, id de borrador…
            $table->string('statement', 500); // texto que el declarante aceptó
            $table->timestamp('declared_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['work_order_id', 'id']);
        });

        Schema::create('work_order_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->foreignId('changed_by_store_manager_id')->nullable()->constrained('store_managers', indexName: 'wo_revisions_manager_fk')->nullOnDelete();
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users', indexName: 'wo_revisions_user_fk')->nullOnDelete();
            $table->string('channel', 20);
            $table->json('changes');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['work_order_id', 'revision']);
        });

        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('report_consent_id');
        });

        Schema::table('work_orders', function (Blueprint $table) {
            $table->unsignedInteger('revision')->default(0)->after('report_status');
            $table->foreignId('report_authorization_id')->nullable()->after('revision')
                ->constrained('work_order_report_authorizations', indexName: 'wo_report_authorization_fk')->nullOnDelete();
        });

        Schema::table('work_order_report_deliveries', function (Blueprint $table) {
            $table->unsignedInteger('order_revision')->default(0)->after('work_order_id');
        });

        Schema::table('contact_consents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('store_manager_id');
            $table->dropConstrainedForeignId('store_id');
        });
    }

    public function down(): void
    {
        Schema::table('contact_consents', function (Blueprint $table) {
            $table->foreignId('store_id')->nullable()->after('reference')->constrained()->nullOnDelete();
            $table->foreignId('store_manager_id')->nullable()->after('store_id')->constrained('store_managers')->nullOnDelete();
        });

        Schema::table('work_order_report_deliveries', function (Blueprint $table) {
            $table->dropColumn('order_revision');
        });

        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropForeign('wo_report_authorization_fk');
            $table->dropColumn(['report_authorization_id', 'revision']);
        });

        Schema::table('work_orders', function (Blueprint $table) {
            $table->foreignId('report_consent_id')->nullable()->constrained('contact_consents')->restrictOnDelete();
        });

        Schema::dropIfExists('work_order_revisions');
        Schema::dropIfExists('work_order_report_authorizations');
        Schema::dropIfExists('work_order_drafts');
    }
};
