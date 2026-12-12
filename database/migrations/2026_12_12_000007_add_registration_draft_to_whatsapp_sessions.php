<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M7: borrador de registro de taller del teléfono (uno a la vez):
 * {nonce, version, status, data: {workshop_name, city, person_name}, expires_at}.
 * Estado conversacional, no fuente de verdad: confirmar crea el taller.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_sessions', function (Blueprint $table) {
            $table->json('registration_draft')->nullable()->after('pending_messages');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_sessions', function (Blueprint $table) {
            $table->dropColumn('registration_draft');
        });
    }
};
