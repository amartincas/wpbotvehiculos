<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mesas y cuenta compartida por mesa.
 *
 * - store_tables: mesas por restaurante. El QR identifica una mesa (no es un
 *   tipo de pedido); su `qr_token` aleatorio solo se resuelve dentro del
 *   restaurante cuyo número recibe el mensaje.
 * - table_sessions: ocupación de una mesa. Una sesión activa = UNA cuenta
 *   (un único Lead) para todos los que se sientan en la mesa. Se cierra con
 *   CERRAR/CANCELAR o expira a los 90 min sin actividad en la cuenta.
 * - table_session_participants: teléfonos unidos a la sesión (QR o encargado).
 * - leads.table_session_id: la cuenta de la sesión (leads.table_id ya existía).
 * - lead_items.added_by_phone / batch: quién agregó cada línea y en qué
 *   ronda (0 = antes de confirmar; 1..n = adiciones posteriores). Una ronda
 *   es solo un lote de líneas para notificar/auditar, no otro pedido.
 * - stores.dine_in_payment: política de pago para NUEVAS sesiones. La cuenta
 *   compartida SOLO existe en sesiones 'pay_later' (pagar al finalizar). Por
 *   defecto 'prepaid': cada pedido en mesa es individual. Cada sesión guarda
 *   su propio payment_mode y el backend valida ese, no el del restaurante.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->string('dine_in_payment', 20)->default('prepaid')->after('prep_time_minutes');
        });

        Schema::create('store_tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('label', 50);
            $table->string('qr_token', 64)->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['store_id', 'label']);
        });

        Schema::create('table_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('table_id')->constrained('store_tables')->cascadeOnDelete();
            $table->unsignedBigInteger('lead_id')->nullable()->index();
            // Política de pago de ESTA sesión, fijada al crearla desde
            // stores.dine_in_payment e inmutable: si el restaurante cambia
            // la configuración, solo afecta a sesiones nuevas.
            $table->string('payment_mode', 20);
            $table->timestamp('started_at');
            // Última modificación de la cuenta: rige la expiración de 90 min.
            $table->timestamp('last_activity_at');
            $table->timestamp('closed_at')->nullable();
            $table->string('close_reason', 20)->nullable(); // closed | cancelled | expired
            $table->timestamps();

            $table->index(['table_id', 'closed_at']);
        });

        Schema::create('table_session_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('table_session_id')->constrained()->cascadeOnDelete();
            $table->string('phone', 20)->index();
            $table->timestamp('joined_at');
            $table->timestamps();

            $table->unique(['table_session_id', 'phone']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->unsignedBigInteger('table_session_id')->nullable()->after('table_id')->index();
        });

        Schema::table('lead_items', function (Blueprint $table) {
            $table->string('added_by_phone', 20)->nullable()->after('notes');
            $table->unsignedSmallInteger('batch')->default(0)->after('added_by_phone');
        });
    }

    public function down(): void
    {
        Schema::table('lead_items', function (Blueprint $table) {
            $table->dropColumn(['added_by_phone', 'batch']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['table_session_id']);
            $table->dropColumn('table_session_id');
        });

        Schema::dropIfExists('table_session_participants');
        Schema::dropIfExists('table_sessions');
        Schema::dropIfExists('store_tables');

        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn('dine_in_payment');
        });
    }
};
