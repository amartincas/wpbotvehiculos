<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Motor de pedidos del MVP: `leads` pasa a ser el pedido y `lead_items` sus
 * líneas. No se crea tabla `orders` ni se elimina ninguna columna legada
 * (total_amount, product_*, extras_* siguen en uso por el flujo actual).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            // Sin default: un pedido nuevo no tiene tipo hasta que el cliente
            // elige dine_in / takeaway / delivery. Los históricos se
            // completan como 'delivery' en el backfill (eran todos domicilios).
            $table->string('order_type', 20)->nullable()->after('status');
            // Sin FK todavía: la tabla de mesas llega en una fase posterior.
            $table->unsignedBigInteger('table_id')->nullable()->after('order_type');
            $table->decimal('subtotal', 12, 2)->default(0)->after('table_id');
            $table->decimal('delivery_fee', 12, 2)->default(0)->after('subtotal');
            $table->decimal('total', 12, 2)->default(0)->after('delivery_fee');
            $table->timestamp('confirmed_at')->nullable()->after('total');
            $table->timestamp('status_changed_at')->nullable()->after('confirmed_at');

            $table->index(['store_id', 'status']);
            $table->index(['store_id', 'customer_phone', 'status']);
        });

        Schema::create('lead_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
            // nullOnDelete: borrar un producto no debe borrar el histórico del pedido.
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('product_name', 191);
            $table->decimal('unit_price', 12, 2);
            $table->unsignedSmallInteger('quantity');
            $table->json('extras')->nullable();
            $table->string('notes', 500)->nullable();
            $table->decimal('line_total', 12, 2);
            $table->timestamps();

            $table->index('lead_id');
        });

        Schema::table('stores', function (Blueprint $table) {
            $table->decimal('delivery_fee', 12, 2)->default(0)->after('store_bound_west');
        });

        $this->backfillExistingLeads();
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn('delivery_fee');
        });

        Schema::dropIfExists('lead_items');

        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'status']);
            $table->dropIndex(['store_id', 'customer_phone', 'status']);
            $table->dropColumn([
                'order_type',
                'table_id',
                'subtotal',
                'delivery_fee',
                'total',
                'confirmed_at',
                'status_changed_at',
            ]);
        });
    }

    /**
     * Los pedidos existentes no se tocan en sus columnas legadas. Solo se
     * completan los campos nuevos para que el histórico sea consultable:
     *  - subtotal/total: precios de BD guardados en el snapshot del pedido
     *    (product_sale_price + extras_sale_total); si no hay snapshot, el
     *    total_amount histórico (único dato disponible).
     *  - confirmed_at/status_changed_at: created_at/updated_at.
     *  - order_type: 'delivery' (el flujo histórico solo atendía domicilios).
     */
    private function backfillExistingLeads(): void
    {
        DB::table('leads')->orderBy('id')->chunkById(500, function ($leads) {
            foreach ($leads as $lead) {
                $fromSnapshot = $lead->product_sale_price !== null
                    ? (float) $lead->product_sale_price + (float) ($lead->extras_sale_total ?? 0)
                    : null;

                $legacyTotal = is_numeric($clean = preg_replace('/[^0-9.]/', '', (string) $lead->total_amount))
                    ? (float) $clean
                    : 0.0;

                $amount = $fromSnapshot ?? $legacyTotal;

                DB::table('leads')->where('id', $lead->id)->update([
                    'subtotal' => $amount,
                    'total' => $amount,
                    'order_type' => 'delivery',
                    'confirmed_at' => $lead->created_at,
                    'status_changed_at' => $lead->updated_at,
                ]);
            }
        });
    }
};
