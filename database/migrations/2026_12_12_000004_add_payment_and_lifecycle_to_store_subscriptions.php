<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M4: cada suscripción nueva queda respaldada por exactamente un pago
 * validado (UNIQUE). Las filas históricas quedan con NULL hasta que el
 * superadmin las vincule a un pago real.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_subscriptions', function (Blueprint $table) {
            $table->foreignId('subscription_payment_id')->nullable()->unique()->after('store_id')
                ->constrained('subscription_payments')->restrictOnDelete();
            $table->dateTime('deactivated_at')->nullable();
            $table->foreignId('deactivated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('deactivation_reason')->nullable();
            $table->boolean('period_override')->default(false);
            $table->text('override_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('store_subscriptions', function (Blueprint $table) {
            $table->dropForeign(['subscription_payment_id']);
            $table->dropUnique(['subscription_payment_id']);
            $table->dropColumn('subscription_payment_id');
            $table->dropConstrainedForeignId('deactivated_by_user_id');
            $table->dropColumn(['deactivated_at', 'deactivation_reason', 'period_override', 'override_reason']);
        });
    }
};
