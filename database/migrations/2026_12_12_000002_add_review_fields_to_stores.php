<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M2: decisión de revisión del registro (approved | rejected). Aprobar no
 * cambia el estado operativo. Las filas existentes quedan en NULL: los
 * talleres históricos se revisan uno por uno (no hay relleno automático).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->string('review_decision', 20)->nullable()->after('status');
            $table->dateTime('reviewed_at')->nullable()->after('review_decision');
            $table->foreignId('reviewed_by_user_id')->nullable()->after('reviewed_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by_user_id');
            $table->dropColumn(['review_decision', 'reviewed_at']);
        });
    }
};
