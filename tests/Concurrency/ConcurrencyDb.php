<?php

namespace Tests\Concurrency;

use Illuminate\Support\Facades\DB;

/**
 * Conexión MariaDB DEDICADA para las pruebas de concurrencia (grupo
 * «mariadb»). Nunca producción: solo se activa si CONCURRENCY_DB_HOST está
 * definido; si no, las pruebas se omiten. La comparten el proceso de la
 * prueba y los workers (procesos PHP independientes).
 */
final class ConcurrencyDb
{
    public const CONNECTION = 'concurrency';

    public static function enabled(): bool
    {
        return (string) getenv('CONCURRENCY_DB_HOST') !== '';
    }

    /** Configura la conexión, la cola nula y el número central de pruebas en ESTE proceso. */
    public static function configure(): void
    {
        config([
            'database.connections.' . self::CONNECTION => [
                'driver' => 'mariadb',
                'host' => getenv('CONCURRENCY_DB_HOST'),
                'port' => getenv('CONCURRENCY_DB_PORT') ?: '3306',
                'database' => getenv('CONCURRENCY_DB_DATABASE') ?: 'wpbot_concurrency',
                'username' => getenv('CONCURRENCY_DB_USERNAME') ?: 'root',
                'password' => getenv('CONCURRENCY_DB_PASSWORD') ?: '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => 'InnoDB',
            ],
            'database.default' => self::CONNECTION,
            // Caché por proceso: el candado de caché NO cruza procesos, así
            // que estas pruebas ejercen la garantía real (bloqueo de fila).
            'cache.default' => 'array',
            'queue.default' => 'null',
            'queue.connections.null' => ['driver' => 'null'],
            'services.whatsapp.phone_number_id' => \Tests\TestCase::CENTRAL_PHONE_NUMBER_ID,
            'services.whatsapp.access_token' => \Tests\TestCase::CENTRAL_ACCESS_TOKEN,
            'services.whatsapp.display_phone' => \Tests\TestCase::CENTRAL_DISPLAY_PHONE,
            'services.whatsapp.business_account_id' => 'waba_central',
        ]);

        DB::purge(self::CONNECTION);
        DB::setDefaultConnection(self::CONNECTION);
    }
}
