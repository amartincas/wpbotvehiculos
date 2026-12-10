<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ampliar el enum para incluir restaurant y system
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE whatsapp_messages MODIFY COLUMN role ENUM('user','assistant','restaurant','system') NOT NULL");
            return;
        }

        // SQLite (tests): el enum es un CHECK; el schema builder reconstruye la tabla.
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->enum('role', ['user', 'assistant', 'restaurant', 'system'])->change();
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE whatsapp_messages MODIFY COLUMN role ENUM('user','assistant') NOT NULL");
            return;
        }

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->enum('role', ['user', 'assistant'])->change();
        });
    }
};
