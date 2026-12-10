<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Pagos, separados del pedido.
 *
 * - payments: UN pago por pedido/cuenta (lead_id único). Una cuenta pay_later
 *   con varias rondas tiene un solo pago. Reintentos (nuevo comprobante tras un
 *   rechazo, cambio de método) actualizan el mismo registro.
 * - stores.payment_methods: métodos habilitados (transfer, local,
 *   cash_on_delivery). NULL = default (local + cash_on_delivery).
 * - stores.payment_instructions: datos para transferir (se muestran al cliente).
 *
 * Pedidos abiertos creados antes de F7 no tenían flujo de pago: se registran
 * con method 'legacy' y status 'exempt' (excluidos del flujo de pagos) para no
 * bloquear su preparación. NO se registran como pagados ni aprobados.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->json('payment_methods')->nullable()->after('dine_in_payment');
            $table->text('payment_instructions')->nullable()->after('payment_methods');
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->unique()->constrained('leads')->cascadeOnDelete();
            $table->unsignedBigInteger('table_session_id')->nullable()->index();
            $table->string('method', 30);
            $table->string('status', 30);
            $table->decimal('amount', 12, 2);
            // Comprobante (transferencia): archivo privado + texto que lo acompañó.
            $table->string('proof_path')->nullable();
            $table->string('proof_mime', 100)->nullable();
            $table->text('proof_caption')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable(); // store_managers.id
            $table->timestamp('rejected_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable(); // store_managers.id
            $table->string('rejection_reason', 255)->nullable();
            $table->timestamp('paid_at')->nullable(); // contra entrega cobrado
            $table->timestamps();

            $table->index(['store_id', 'status']);
        });

        $this->backfillOpenLegacyOrders();
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');

        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn(['payment_methods', 'payment_instructions']);
        });
    }

    private function backfillOpenLegacyOrders(): void
    {
        $open = DB::table('leads')
            ->whereNotIn('status', ['borrador', 'entregado', 'cancelado'])
            ->get(['id', 'store_id', 'total']);

        foreach ($open as $lead) {
            DB::table('payments')->insert([
                'store_id' => $lead->store_id,
                'lead_id' => $lead->id,
                'method' => 'legacy',
                'status' => 'exempt',
                'amount' => $lead->total ?? 0,
                'approved_at' => null,
                'approved_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if ($open->isNotEmpty()) {
            Log::info('payments: pedidos abiertos anteriores a F7 marcados como exentos del flujo de pagos', ['count' => $open->count()]);
        }
    }
};
