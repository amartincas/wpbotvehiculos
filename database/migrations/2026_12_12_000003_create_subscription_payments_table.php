<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M3: pagos de suscripción registrados manualmente (sin pasarela, sin datos
 * de tarjeta). Estados: received → validated | rejected; validated → rejected
 * solo por reversión explícita. Ningún pago se edita.
 *
 * reference_active: referencia efectiva (NULL si el pago está rechazado).
 * UNIQUE(store_id, method, reference_active) impide dos pagos vigentes con la
 * misma referencia en el mismo taller y método; un pago rechazado libera su
 * referencia para el pago corregido. Los NULL no participan del índice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->restrictOnDelete();

            // Copia del plan contratado al registrar el pago.
            $table->string('plan_code', 30);
            $table->unsignedSmallInteger('duration_value');
            $table->string('duration_unit', 10);

            $table->decimal('amount', 12, 2);
            $table->char('currency', 3)->default('COP');
            $table->string('method', 20);
            $table->string('reference', 100)->nullable();
            $table->string('reference_active', 100)->nullable()
                ->storedAs("CASE WHEN status <> 'rejected' THEN reference END");
            $table->date('received_at');

            $table->string('status', 20)->default('received');

            $table->dateTime('validated_at')->nullable();
            $table->foreignId('validated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('validation_note')->nullable();

            $table->dateTime('rejected_at')->nullable();
            $table->foreignId('rejected_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('rejection_reason')->nullable();

            $table->foreignId('replaces_payment_id')->nullable()->constrained('subscription_payments')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['store_id', 'status']);
            $table->unique(['store_id', 'method', 'reference_active'], 'subscription_payments_reference_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
    }
};
