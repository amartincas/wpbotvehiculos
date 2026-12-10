<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Autorizaciones declaradas por un taller: quién la declaró (taller y
 * personal por WhatsApp, o usuario del panel) queda como evidencia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_consents', function (Blueprint $table) {
            $table->foreignId('store_id')->nullable()->after('reference')->constrained()->nullOnDelete();
            $table->foreignId('store_manager_id')->nullable()->after('store_id')->constrained('store_managers')->nullOnDelete();
            $table->index('reference');
        });
    }

    public function down(): void
    {
        Schema::table('contact_consents', function (Blueprint $table) {
            $table->dropIndex(['reference']);
            $table->dropConstrainedForeignId('store_manager_id');
            $table->dropConstrainedForeignId('store_id');
        });
    }
};
