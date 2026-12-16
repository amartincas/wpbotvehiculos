<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fotografías de órdenes de trabajo recibidas por WhatsApp (aditiva).
 *
 * - Pertenecen al TALLER (store_id), no al gestor que las envió: cualquier
 *   gestor activo del taller puede verlas y asociarlas.
 * - wamid UNIQUE: un reintento del webhook no duplica la foto.
 * - path: archivo en el disco privado `local` (nunca público); NULL cuando
 *   la foto pendiente venció y su archivo se eliminó.
 * - Estados: pending → attached (botón) → pending (retirada de una orden
 *   abierta) … ; pending → expired (vencimiento). work_order_id solo con
 *   attached.
 * - batch_id agrupa las fotos enviadas seguidas por el mismo gestor (un
 *   envío de varias fotos se asocia con un solo botón).
 * - work_order_photo_events: trazabilidad completa (recepción, placa,
 *   asociación, retiro, reenvío y vencimiento, con quién y cuándo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_order_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('work_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('batch_id')->nullable();
            $table->string('plate', 20)->nullable();
            $table->foreignId('sender_store_manager_id')->nullable()->constrained('store_managers')->nullOnDelete();
            $table->string('sender_phone', 20);
            $table->string('wamid', 191)->unique();
            $table->string('media_id', 128);
            $table->text('caption')->nullable();
            $table->string('mime_type', 100);
            $table->unsignedInteger('size_bytes');
            $table->string('path', 255)->nullable();
            $table->string('status', 20);
            $table->dateTime('pending_since')->nullable();
            $table->foreignId('attached_by_store_manager_id')->nullable()->constrained('store_managers')->nullOnDelete();
            $table->dateTime('attached_at')->nullable();
            $table->dateTime('expired_at')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'status', 'pending_since']);
            $table->index(['store_id', 'sender_phone', 'created_at']);
            $table->index(['work_order_id', 'status']);
            $table->index('batch_id');
        });

        Schema::create('work_order_photo_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_photo_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('work_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('store_manager_id')->nullable()->constrained('store_managers')->nullOnDelete();
            $table->string('action', 20);
            $table->json('details')->nullable();
            $table->dateTime('created_at');

            $table->index(['work_order_photo_id', 'id']);
            $table->index(['work_order_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_order_photo_events');
        Schema::dropIfExists('work_order_photos');
    }
};
