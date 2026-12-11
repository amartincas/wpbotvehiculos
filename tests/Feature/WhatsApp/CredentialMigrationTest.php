<?php

use App\Models\Store;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Migración histórica bajo prueba. Su down() vuelve a crear las columnas
 * wa_* de la plataforma, así que antes se revierte (en orden inverso) la
 * migración posterior que las reintrodujo para el número central.
 */
function credentialMigration(): object
{
    (require database_path('migrations/2026_12_11_000001_add_central_whatsapp_credentials_to_platform_settings.php'))->down();

    return require database_path('migrations/2026_10_04_000001_move_whatsapp_credentials_to_stores.php');
}

it('mueve las credenciales del número compartido al store activo más antiguo', function () {
    $migration = credentialMigration();
    $migration->down();

    $inactive = DB::table('stores')->insertGetId(['name' => 'Inactivo', 'status' => 'inactive', 'created_at' => now(), 'updated_at' => now()]);
    $active = DB::table('stores')->insertGetId(['name' => 'Activo', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $other = DB::table('stores')->insertGetId(['name' => 'Otro activo', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    DB::table('whatsapp_platform_settings')->insert([
        'id' => 1,
        'wa_phone_number_id' => 'pnid_compartido',
        'wa_business_account_id' => 'waba_1',
        'wa_access_token' => Crypt::encryptString('token-compartido'),
        'wa_verify_token' => Crypt::encryptString('verify'),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $migration->up();

    $store = Store::find($active);
    expect($store->wa_phone_number_id)->toBe('pnid_compartido')
        ->and($store->wa_business_account_id)->toBe('waba_1')
        ->and($store->wa_access_token)->toBe('token-compartido')
        ->and($store->wa_connected_at)->not->toBeNull()
        ->and(Store::find($inactive)->wa_phone_number_id)->toBeNull()
        ->and(Store::find($other)->wa_phone_number_id)->toBeNull();

    expect(Schema::hasColumn('whatsapp_platform_settings', 'wa_access_token'))->toBeFalse()
        ->and(Schema::hasColumn('whatsapp_platform_settings', 'wa_phone_number_id'))->toBeFalse()
        ->and(Schema::hasColumn('whatsapp_platform_settings', 'wa_business_account_id'))->toBeFalse();

    // El verify token no tiene destino en BD (va a .env): se conserva para no perderlo.
    $verify = DB::table('whatsapp_platform_settings')->where('id', 1)->value('wa_verify_token');
    expect(Crypt::decryptString($verify))->toBe('verify');
});

it('deja registrado en el log qué store recibió el número compartido', function () {
    $migration = credentialMigration();
    $migration->down();

    $active = DB::table('stores')->insertGetId(['name' => 'Activo', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('whatsapp_platform_settings')->insert([
        'id' => 1,
        'wa_phone_number_id' => 'pnid_compartido',
        'wa_access_token' => Crypt::encryptString('tok'),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    \Illuminate\Support\Facades\Log::spy();
    $migration->up();

    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
        ->withArgs(fn ($message, $context = []) => str_contains($message, 'número compartido asignado')
            && $context['store_id'] === $active
            && $context['phone_number_id'] === 'pnid_compartido'
            && !array_key_exists('wa_access_token', $context))
        ->once();
});

it('no falla si no había credenciales de plataforma', function () {
    $migration = credentialMigration();
    $migration->down();
    DB::table('stores')->insert(['name' => 'Activo', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    $migration->up();

    expect(Store::whereNotNull('wa_phone_number_id')->count())->toBe(0);
});
