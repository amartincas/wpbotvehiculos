<?php

/*
 * Utilidades compartidas de las pruebas de concurrencia en MariaDB: workers
 * como procesos PHP independientes (worker.php), espera de bloqueos y
 * arranque simultáneo con barrera de archivo.
 */

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Concurrency\ConcurrencyDb;

/** Deja la conexión sin transacciones abiertas y borra las barreras. */
function ccCleanup(): void
{
    if (ConcurrencyDb::enabled()) {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::disconnect(ConcurrencyDb::CONNECTION);
    }

    foreach ($GLOBALS['ccBarriers'] ?? [] as $barrier) {
        foreach (glob($barrier . '*') ?: [] as $file) {
            @unlink($file);
        }
    }
    $GLOBALS['ccBarriers'] = [];
}

/** Prepara la base dedicada: configuración, migrate:fresh y REPEATABLE READ. */
function ccFreshDatabase(): void
{
    if (!ConcurrencyDb::enabled()) {
        test()->markTestSkipped('Definir CONCURRENCY_DB_HOST (MariaDB de pruebas dedicada).');
    }

    ConcurrencyDb::configure();
    test()->artisan('migrate:fresh', ['--database' => ConcurrencyDb::CONNECTION, '--force' => true])->assertSuccessful();

    expect(DB::selectOne('SELECT @@tx_isolation AS iso')->iso)->toBe('REPEATABLE-READ');
}

function ccWorker(string $action, array $args = []): Process
{
    $process = new Process([PHP_BINARY, base_path('tests/Concurrency/worker.php'), $action, json_encode($args)], base_path());
    $process->setTimeout(90);
    $process->start();

    return $process;
}

function ccResult(Process $process): array
{
    $process->wait();
    $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));
    $result = json_decode(end($lines) ?: 'null', true);

    expect($result)->toBeArray("Salida del worker: {$process->getOutput()} {$process->getErrorOutput()}");

    return $result;
}

/** Espera a que $count conexiones de workers queden esperando un bloqueo de fila. */
function ccAwaitLockWait(Process $process, float $seconds = 20, int $count = 1): void
{
    $until = microtime(true) + $seconds;

    while (microtime(true) < $until) {
        // INNODB_LOCK_WAITS (si el servidor lo expone) o, en MariaDB 10.4 —que no
        // lista la transacción en espera—, otra conexión detenida ≥ 1 s en una
        // sentencia bloqueante (FOR UPDATE / LOCK IN SHARE MODE).
        $waiting = (int) DB::selectOne('SELECT COUNT(*) AS n FROM information_schema.INNODB_LOCK_WAITS')->n >= $count
            || (int) DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND TIME >= 1 AND COMMAND IN ('Query', 'Execute') AND (INFO LIKE '%for update%' OR INFO LIKE '%lock in share mode%')")->n >= $count;

        if ($waiting) {
            return;
        }

        if (!$process->isRunning()) {
            throw new RuntimeException('El worker terminó sin bloquearse: ' . $process->getOutput() . $process->getErrorOutput());
        }

        usleep(20_000);
    }

    throw new RuntimeException('El worker no llegó a esperar el bloqueo: '
        . json_encode(DB::select('SELECT ID, COMMAND, TIME, STATE, LEFT(INFO, 120) AS q FROM information_schema.PROCESSLIST'))
        . json_encode(DB::select('SELECT trx_state, trx_mysql_thread_id, trx_query FROM information_schema.INNODB_TRX')));
}

/** Arranca dos workers y los suelta a la vez cuando ambos están listos. */
function ccRace(string $action, array $a, array $b, ?string $actionB = null): array
{
    $barrier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wpbot-cc-' . uniqid();
    $GLOBALS['ccBarriers'][] = $barrier;
    $p1 = ccWorker($action, [...$a, 'barrier' => $barrier, 'tag' => 'a']);
    $p2 = ccWorker($actionB ?? $action, [...$b, 'barrier' => $barrier, 'tag' => 'b']);

    $until = microtime(true) + 30;
    while (!(file_exists("{$barrier}.a") && file_exists("{$barrier}.b")) && microtime(true) < $until) {
        usleep(5_000);
    }
    touch($barrier);

    return [ccResult($p1), ccResult($p2)];
}
