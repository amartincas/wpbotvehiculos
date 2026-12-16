<?php

/*
 * Etapa 2 sobre MariaDB REAL (REPEATABLE READ, InnoDB), con procesos PHP
 * independientes (worker.php):
 * - apertura concurrente del mismo borrador y de la misma referencia;
 * - finalización concurrente de la misma orden;
 * - restricciones de M2b (NOT NULL sin default y CHECK), aborto ante datos
 *   incoherentes, atomicidad del ALTER y escrituras del código anterior
 *   concurrentes con la migración.
 *
 * Solo corre con CONCURRENCY_DB_HOST (base dedicada; migrate:fresh). La
 * versión del servidor la imprime la prueba de M2b: lo probado aquí vale
 * para ESA versión, no para otra.
 */

use App\Models\Store;
use App\Models\StoreManager;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;
use App\Models\WorkOrderRevision;
use App\Services\Workshop\DraftDecision;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

uses(Tests\TestCase::class)->group('mariadb');

afterEach(fn () => ccCleanup());

beforeEach(function () {
    ccFreshDatabase();

    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller Concurrencia']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => '573101111111', 'name' => 'Luis']);
    $this->mechanic2 = StoreManager::create(['store_id' => $this->store->id, 'phone' => '573103333333', 'name' => 'Ana']);
    $this->actor = WorkOrderActor::whatsapp($this->mechanic);
});

function lcDraft(string $plate = 'ABC123'): WorkOrderDraft
{
    return app(WorkOrderDraftService::class)->propose(test()->actor, ['plate' => $plate, 'services' => [['description' => 'Aceite']]])->draft;
}

function lcColumn(string $column): object
{
    return DB::selectOne('SELECT IS_NULLABLE AS nullable, COLUMN_DEFAULT AS `default` FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['work_orders', $column]);
}

function lcConstraints(): array
{
    return collect(DB::select("SELECT CONSTRAINT_NAME AS name FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'work_orders' AND CONSTRAINT_TYPE = 'CHECK' ORDER BY CONSTRAINT_NAME"))->pluck('name')->all();
}

function lcInconsistentRows(): int
{
    return (int) DB::selectOne("SELECT COUNT(*) AS n FROM work_orders WHERE status IS NULL OR status NOT IN ('open', 'finalized') OR (status = 'open' AND finalized_at IS NOT NULL) OR (status = 'finalized' AND finalized_at IS NULL)")->n;
}

function lcRollbackM2b(): void
{
    // Solo M2b, con su propio down(), y queda pendiente en la tabla de
    // migraciones: no depende de qué migración sea la última.
    (require database_path('migrations/2026_12_15_000003_close_work_order_status.php'))->down();
    DB::table('migrations')->where('migration', '2026_12_15_000003_close_work_order_status')->delete();

    expect(lcColumn('status')->nullable)->toBe('YES');
}

function lcLegacyInsert(array $extra = []): int
{
    return DB::table('work_orders')->insertGetId([
        'store_id' => test()->store->id, 'vehicle_id' => Vehicle::firstOrCreate(['plate' => 'LEG001'])->id, 'service_date' => '2026-12-01',
        'source' => 'whatsapp', 'report_status' => 'pending', 'revision' => 0, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => now(), ...$extra,
    ]);
}

// ── Apertura concurrente ─────────────────────────────────────────────────

it('dos aprobaciones del mismo borrador que esperan a la vez el mismo bloqueo crean una sola orden', function () {
    $draft = lcDraft();
    $args = ['draft_id' => $draft->id, 'version' => $draft->version, 'manager_id' => $this->mechanic->id];

    DB::beginTransaction();
    WorkOrderDraft::withoutGlobalScope('store')->lockForUpdate()->find($draft->id);

    $p1 = ccWorker('approve', $args);
    $p2 = ccWorker('approve', $args);
    ccAwaitLockWait($p1, count: 2); // los dos esperan el mismo bloqueo: superposición garantizada
    DB::commit();

    $results = [ccResult($p1), ccResult($p2)];
    $codes = array_column($results, 'code');
    sort($codes);

    expect($codes)->toBe([DraftDecision::ALREADY_APPROVED, DraftDecision::APPROVED])
        ->and($results[0]['order_id'])->toBe($results[1]['order_id'])
        ->and(WorkOrder::withoutGlobalScope('store')->where('source_reference', "draft:{$draft->id}")->count())->toBe(1)
        ->and(WorkOrder::withoutGlobalScope('store')->count())->toBe(1)
        ->and($draft->fresh()->only(['status', 'work_order_id']))->toBe(['status' => WorkOrderDraft::APPROVED, 'work_order_id' => $results[0]['order_id']]);
});

it('carrera libre repetida: cada borrador aprobado a la vez en dos procesos produce una sola orden abierta', function () {
    foreach (range(1, 5) as $i) {
        $draft = lcDraft('RAC00' . $i);
        $args = ['draft_id' => $draft->id, 'version' => $draft->version, 'manager_id' => $this->mechanic->id];

        [$r1, $r2] = ccRace('approve', $args, $args);
        $codes = [$r1['code'] ?? $r1, $r2['code'] ?? $r2];
        sort($codes);

        expect($codes)->toBe([DraftDecision::ALREADY_APPROVED, DraftDecision::APPROVED])
            ->and($r1['order_id'])->toBe($r2['order_id'])
            ->and(WorkOrder::withoutGlobalScope('store')->where('source_reference', "draft:{$draft->id}")->sole()->status)->toBe(WorkOrder::STATUS_OPEN);
    }

    expect(WorkOrder::withoutGlobalScope('store')->count())->toBe(5);
});

it('barrera del índice único sin el bloqueo del borrador: register() con la misma referencia en dos procesos devuelve la misma orden', function () {
    foreach (range(1, 5) as $i) {
        $args = ['manager_id' => $this->mechanic->id, 'reference' => "draft:race-{$i}", 'input' => ['plate' => 'UNQ00' . $i]];

        [$r1, $r2] = ccRace('register', $args, $args);
        $created = [$r1['created'] ?? $r1, $r2['created'] ?? $r2];
        sort($created);

        expect($created)->toBe([false, true])
            ->and($r1['order_id'])->toBe($r2['order_id'])
            ->and(WorkOrder::withoutGlobalScope('store')->where('source_reference', "draft:race-{$i}")->count())->toBe(1);
    }
});

// ── Finalización concurrente ─────────────────────────────────────────────

it('dos gestores finalizan la misma orden a la vez: una sola finalización, una revisión, la otra es idempotente', function () {
    $order = app(WorkOrderService::class)->register($this->actor, ['plate' => 'FIN001', 'services' => [['description' => 'Aceite']]])->order;

    DB::beginTransaction();
    WorkOrder::withoutGlobalScope('store')->lockForUpdate()->find($order->id);

    $p1 = ccWorker('finalize', ['order_id' => $order->id, 'manager_id' => $this->mechanic->id, 'revision' => 0]);
    $p2 = ccWorker('finalize', ['order_id' => $order->id, 'manager_id' => $this->mechanic2->id, 'revision' => 0]);
    ccAwaitLockWait($p1, count: 2);
    DB::commit();

    $results = [ccResult($p1), ccResult($p2)];
    $already = array_column($results, 'already');
    sort($already);
    $fresh = $order->fresh();

    expect($already)->toBe([false, true])
        ->and(array_unique(array_column($results, 'revision')))->toBe([1])
        ->and($fresh->only(['status', 'revision']))->toBe(['status' => WorkOrder::STATUS_FINALIZED, 'revision' => 1])
        ->and($fresh->finalized_at)->not->toBeNull()
        ->and(WorkOrderRevision::where('work_order_id', $order->id)->count())->toBe(1)
        ->and(lcInconsistentRows())->toBe(0);
});

// ── M2b en MariaDB ───────────────────────────────────────────────────────

it('tras M2b: status NOT NULL sin default y los CHECK rechazan estados vacíos, inválidos o incoherentes', function () {
    fwrite(STDERR, "\n[MariaDB de prueba: " . DB::selectOne('SELECT VERSION() AS v')->v . "]\n");

    expect(lcColumn('status')->nullable)->toBe('NO')
        ->and(lcColumn('status')->default)->toBeNull()
        ->and(lcConstraints())->toBe(['wo_status_finalized_at', 'wo_status_valid']);

    foreach ([
        'sin estado (código anterior)' => [],
        'estado vacío' => ['status' => ''],
        'estado inválido' => ['status' => 'closed'],
        'finalizada sin fecha' => ['status' => 'finalized'],
        'abierta con fecha' => ['status' => 'open', 'finalized_at' => now()],
    ] as $case => $row) {
        expect(fn () => lcLegacyInsert($row))->toThrow(QueryException::class, null, $case);
    }

    expect(lcLegacyInsert(['status' => 'open']))->toBeInt()
        ->and(lcLegacyInsert(['status' => 'finalized', 'finalized_at' => now()]))->toBeInt();
});

it('M2b aborta sin tocar el esquema si hay datos incoherentes; corregidos, se aplica', function () {
    lcRollbackM2b();
    $bad = lcLegacyInsert(['status' => 'open', 'finalized_at' => now()]);

    expect(fn () => Artisan::call('migrate', ['--force' => true]))->toThrow(RuntimeException::class, 'M2b abortada');
    expect(lcColumn('status')->nullable)->toBe('YES')
        ->and(lcColumn('status')->default)->toContain('finalized')
        ->and(lcConstraints())->toBe([]);

    DB::table('work_orders')->where('id', $bad)->update(['finalized_at' => null]);

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(lcColumn('status')->nullable)->toBe('NO')
        ->and(lcConstraints())->toBe(['wo_status_finalized_at', 'wo_status_valid']);
});

it('el ALTER de M2b es atómico: una fila incoherente lo hace fallar entero y la tabla sigue como en M2a', function () {
    lcRollbackM2b();
    $legacy = lcLegacyInsert(); // DEFAULT transitorio: finalized sin fecha
    $m2b = require database_path('migrations/2026_12_15_000003_close_work_order_status.php');

    expect(fn () => $m2b->closeTable())->toThrow(QueryException::class);
    expect(lcColumn('status')->nullable)->toBe('YES')
        ->and(lcConstraints())->toBe([])
        ->and(DB::select("SHOW INDEX FROM work_orders WHERE Key_name = 'wo_store_status_vehicle_idx'"))->toBe([]);

    // La migración completa rellena primero la fecha histórica y cierra la tabla.
    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(DB::table('work_orders')->where('id', $legacy)->first(['status', 'finalized_at', 'created_at']))
        ->toMatchObject(['status' => 'finalized', 'finalized_at' => '2026-12-01 10:00:00']);
});

it('una inserción del código anterior concurrente con M2b nunca deja datos incoherentes', function () {
    foreach (range(1, 3) as $i) {
        lcRollbackM2b();

        [$migration, $insert] = ccRace('migrate', [], ['store_id' => $this->store->id, 'vehicle_id' => Vehicle::firstOrCreate(['plate' => 'LEG001'])->id], 'legacy_insert');

        // Resultados válidos: el INSERT entra antes (fila finalized sin fecha:
        // el relleno la corrige o el ALTER falla entero) o espera al ALTER y
        // entonces falla por NOT NULL. Si la migración falló, se repite.
        if (($migration['exit'] ?? 1) !== 0) {
            expect(lcColumn('status')->nullable)->toBe('YES');
            expect(Artisan::call('migrate', ['--force' => true]))->toBe(0);
        }

        expect(lcColumn('status')->nullable)->toBe('NO')
            ->and(lcConstraints())->toBe(['wo_status_finalized_at', 'wo_status_valid'])
            ->and(lcInconsistentRows())->toBe(0)
            ->and(isset($insert['inserted']) || isset($insert['exception']))->toBeTrue();
    }
});
