<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M8: comprobantes de pago recibidos por WhatsApp (EVIDENCIA, no pagos).
 *
 * El pago sigue viviendo solo en subscription_payments: el superadmin lo
 * registra desde el comprobante (monto, método y fecha leídos por él) y
 * entonces el comprobante queda vinculado (subscription_payment_id). Un
 * comprobante no valida pagos ni activa talleres.
 *
 * - wamid UNIQUE: un reintento del mismo mensaje no duplica el comprobante.
 * - subscription_payment_id UNIQUE: un pago respalda a lo sumo un comprobante.
 * - path: archivo en el disco privado `local` (nunca público).
 * - Estados: pending → linked (pago registrado) | rejected (con motivo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            $table->string('sender_phone', 20);
            $table->string('wamid', 191)->unique();
            $table->string('media_type', 10);
            $table->string('mime_type', 100);
            $table->string('path', 255);
            $table->unsignedInteger('size_bytes');

            $table->string('status', 20)->default('pending');
            $table->foreignId('subscription_payment_id')->nullable()->unique()
                ->constrained('subscription_payments')->restrictOnDelete();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_receipts');
    }
};
