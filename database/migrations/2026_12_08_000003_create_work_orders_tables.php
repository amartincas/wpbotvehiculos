<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Órdenes de trabajo: pertenecen al taller que las registra (procedencia) y
 * apuntan al vehículo global. El cliente es opcional (teléfono y nombre son
 * una foto del momento de la orden). El envío del informe es independiente
 * del registro: cada intento queda en work_order_report_deliveries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_orders', function (Blueprint $table) {
            $table->id();
            // Historial: borrar un taller con órdenes no debe borrarlas.
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->foreignId('customer_contact_id')->nullable()->constrained('contacts')->restrictOnDelete();
            $table->string('customer_phone', 20)->nullable();
            $table->string('customer_name', 100)->nullable();
            $table->date('service_date');
            $table->unsignedInteger('mileage')->nullable();
            $table->text('notes')->nullable();
            $table->date('next_service_date')->nullable();
            $table->unsignedInteger('next_service_mileage')->nullable();
            $table->string('source', 20);
            // Idempotencia: WAMID del mensaje que originó la orden.
            $table->string('source_reference', 191)->nullable()->unique();
            $table->foreignId('created_by_store_manager_id')->nullable()->constrained('store_managers')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // Autorización (declarada por el taller) para enviar el informe al teléfono actual.
            $table->foreignId('report_consent_id')->nullable()->constrained('contact_consents')->restrictOnDelete();
            $table->string('report_status', 20)->default('pending');
            $table->timestamps();

            $table->index(['store_id', 'service_date']);
            $table->index(['vehicle_id', 'service_date']);
            $table->index('customer_contact_id');
        });

        Schema::create('work_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('description', 500);
            $table->decimal('cost', 12, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('work_order_report_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->string('recipient_phone', 20);
            $table->string('channel', 20); // text | template
            $table->string('template_name', 512)->nullable();
            $table->string('status', 20); // queued | sent | delivered | read | failed
            $table->string('error', 255)->nullable();
            $table->string('wamid', 191)->nullable()->index();
            $table->foreignId('whatsapp_message_id')->nullable()->constrained('whatsapp_messages')->nullOnDelete();
            $table->string('requested_via', 20); // whatsapp | panel
            // Nombre explícito: el automático supera los 64 caracteres de MySQL.
            $table->foreignId('requested_by_store_manager_id')->nullable()->constrained('store_managers', indexName: 'wo_report_deliveries_manager_fk')->nullOnDelete();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('attempted_at')->nullable();
            $table->timestamps();

            $table->index(['work_order_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_order_report_deliveries');
        Schema::dropIfExists('work_order_items');
        Schema::dropIfExists('work_orders');
    }
};
