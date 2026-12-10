<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plantillas de plataforma (número central, una WABA): store_id deja de ser
 * obligatorio y se conserva solo como dato heredado.
 *
 * meta_status: estado de aprobación en Meta, registrado manualmente. Nada se
 * asume aprobado: el valor inicial (también para las existentes) es
 * 'pending' y solo las 'approved' se pueden enviar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_templates', function (Blueprint $table) {
            $table->unsignedBigInteger('store_id')->nullable()->change();
            $table->string('meta_status', 20)->default('pending')->after('type');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_templates', function (Blueprint $table) {
            $table->dropColumn('meta_status');
            $table->unsignedBigInteger('store_id')->nullable(false)->change();
        });
    }
};
