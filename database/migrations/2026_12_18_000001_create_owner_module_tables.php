<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo del propietario (aditiva; no toca tablas existentes).
 *
 * - owner_vehicles: vínculo CONFIRMADO por el propietario (botón) entre su
 *   contacto y un vehículo. Distinto de vehicle_owners (propiedad declarada
 *   por talleres, que no concede acceso). El vínculo no da acceso a órdenes
 *   de terceros: solo a las órdenes en que su número fue el cliente y a sus
 *   propios registros.
 * - owner_drafts: propuestas con vista previa y botones (vincular, registrar,
 *   corregir, eliminar, recordatorios). Nada se guarda sin el botón.
 * - vehicle_maintenance_records: trabajos y compras DECLARADOS por el
 *   propietario (owner_reported, unverified). No son órdenes de taller.
 * - owner_reminders: recordatorios por fecha y/o kilometraje.
 * - owner_activity_events: trazabilidad (solo inserción) de altas,
 *   modificaciones y eliminaciones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_vehicles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->string('status', 20);
            $table->timestamp('linked_at');
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->unique(['contact_id', 'vehicle_id']);
            $table->index('vehicle_id');
        });

        Schema::create('owner_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained()->restrictOnDelete();
            $table->string('kind', 40);
            $table->string('status', 20);
            $table->json('data');
            $table->string('nonce', 40);
            // WAMID del mensaje que la originó (reintentos) y del botón que la decidió.
            $table->string('source_message_id', 191)->nullable();
            $table->string('decided_message_id', 191)->nullable();
            $table->unsignedBigInteger('result_id')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['contact_id', 'status']);
            $table->unique(['contact_id', 'kind', 'source_message_id']);
        });

        Schema::create('vehicle_maintenance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            // Una propuesta confirmada crea a lo sumo un registro.
            $table->foreignId('owner_draft_id')->unique()->constrained('owner_drafts')->restrictOnDelete();
            $table->string('event_type', 30);
            $table->date('event_date');
            $table->string('description', 500);
            $table->string('provider', 150)->nullable();
            $table->unsignedInteger('mileage')->nullable();
            $table->decimal('amount', 12, 2)->nullable();
            $table->text('notes')->nullable();
            $table->string('source', 30);
            $table->string('verification_status', 20);
            $table->unsignedInteger('revision')->default(1);
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();

            $table->index(['contact_id', 'vehicle_id', 'event_date'], 'vmr_contact_vehicle_date_index'); // nombre explícito: el generado supera 64 caracteres (MariaDB)
        });

        Schema::create('owner_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained()->restrictOnDelete();
            $table->foreignId('vehicle_id')->constrained()->restrictOnDelete();
            $table->foreignId('owner_draft_id')->unique()->constrained('owner_drafts')->restrictOnDelete();
            $table->foreignId('based_on_record_id')->nullable()->constrained('vehicle_maintenance_records')->restrictOnDelete();
            $table->string('title', 150);
            $table->date('due_date')->nullable();
            $table->unsignedInteger('due_mileage')->nullable();
            $table->string('status', 20);
            // Cada cambio sube la versión: un job programado con otra versión no envía.
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('delivery_outcome', 40)->nullable();
            // Intentos de entrega reclamados (los reintentos solo ocurren cuando Meta garantiza que no lo aceptó).
            $table->unsignedTinyInteger('delivery_attempts')->default(0);
            // Mensaje local del último intento: su delivery_status (webhooks de Meta por WAMID) dice si
            // WhatsApp lo entregó, lo leyó o informó un fallo. Sin FK: el historial de chat no debe quedar atado.
            $table->unsignedBigInteger('whatsapp_message_id')->nullable();
            $table->timestamps();

            $table->index(['contact_id', 'status']);
            // Recuperación de recordatorios vencidos (la base de datos es la fuente de verdad, no la cola).
            $table->index(['status', 'scheduled_for']);
        });

        Schema::create('owner_activity_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained()->restrictOnDelete();
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->string('action', 40);
            $table->json('details')->nullable();
            $table->string('reference', 191)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_id']);
            $table->index('contact_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_activity_events');
        Schema::dropIfExists('owner_reminders');
        Schema::dropIfExists('vehicle_maintenance_records');
        Schema::dropIfExists('owner_drafts');
        Schema::dropIfExists('owner_vehicles');
    }
};
