<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M1: añade 'pending' (solicitud en revisión) al ENUM de stores.status.
 * El valor va AL FINAL (en MySQL 8 es un cambio solo de metadatos) y el
 * default pasa a 'pending': una fila insertada fuera de los servicios queda
 * en revisión y no opera. Los valores existentes no cambian.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE stores MODIFY COLUMN status ENUM('active','inactive','demo','pending') NOT NULL DEFAULT 'pending'");

            return;
        }

        // SQLite (tests): el enum es un CHECK; el schema builder reconstruye la tabla.
        Schema::table('stores', function (Blueprint $table) {
            $table->enum('status', ['active', 'inactive', 'demo', 'pending'])->default('pending')->change();
        });
    }

    public function down(): void
    {
        if (DB::table('stores')->where('status', 'pending')->exists()) {
            throw new RuntimeException("Hay talleres en estado 'pending': revíselos antes de revertir esta migración.");
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE stores MODIFY COLUMN status ENUM('active','inactive','demo') NOT NULL DEFAULT 'active'");

            return;
        }

        Schema::table('stores', function (Blueprint $table) {
            $table->enum('status', ['active', 'inactive', 'demo'])->default('active')->change();
        });
    }
};
