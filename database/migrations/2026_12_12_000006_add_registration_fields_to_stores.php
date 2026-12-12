<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M6: datos del registro de un taller por WhatsApp.
 * - city: ciudad declarada por el solicitante.
 * - registered_by_contact_id: contacto que envió la solicitud (NULL en los
 *   talleres creados desde el panel o anteriores a este flujo).
 * - registration_reference: 'wsr:{nonce}' del borrador confirmado. UNIQUE:
 *   última defensa contra una doble confirmación (MySQL/MariaDB y SQLite
 *   admiten varios NULL).
 * Índice (registered_by_contact_id, status): "¿este contacto ya tiene una
 * solicitud pendiente?".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->string('city', 100)->nullable()->after('name');
            $table->foreignId('registered_by_contact_id')->nullable()->after('reviewed_by_user_id')
                ->constrained('contacts')->nullOnDelete();
            $table->string('registration_reference', 64)->nullable()->unique()->after('registered_by_contact_id');

            $table->index(['registered_by_contact_id', 'status'], 'stores_registered_by_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->dropForeign(['registered_by_contact_id']);
            $table->dropIndex('stores_registered_by_status_index');
            $table->dropUnique(['registration_reference']);
            $table->dropColumn(['city', 'registered_by_contact_id', 'registration_reference']);
        });
    }
};
