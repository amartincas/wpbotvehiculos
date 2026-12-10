<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identidad por teléfono, independiente de `users` (cuentas del panel).
 *
 * - contacts: una fila por teléfono normalizado (único). La pertenencia a
 *   talleres NO se duplica aquí: vive en store_managers y se relaciona por
 *   teléfono. owner_registered_at marca el registro como propietario
 *   (hecho por WhatsApp).
 * - contact_consents: registro de solo inserción de cada otorgamiento o
 *   revocación de consentimiento, con su origen y evidencia. El estado
 *   vigente de un propósito es su último registro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20)->unique();
            $table->string('name', 100)->nullable();
            $table->timestamp('owner_registered_at')->nullable();
            $table->timestamps();
        });

        Schema::create('contact_consents', function (Blueprint $table) {
            $table->id();
            // Sin cascada: la evidencia de consentimiento no se borra en silencio.
            $table->foreignId('contact_id')->constrained()->restrictOnDelete();
            $table->string('purpose', 50);
            $table->boolean('granted');
            $table->string('source', 30);
            // Evidencia: WAMID del mensaje o botón, u otra referencia.
            $table->string('reference', 191)->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['contact_id', 'purpose', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_consents');
        Schema::dropIfExists('contacts');
    }
};
