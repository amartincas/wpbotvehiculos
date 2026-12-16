<?php

/*
 * Etapa 3 sobre MariaDB REAL (REPEATABLE READ, InnoDB), con procesos PHP
 * independientes (worker.php): confirmación concurrente de propuestas de
 * cambios sobre la misma orden abierta.
 * - dos gestores confirman a la vez propuestas distintas de la misma
 *   revisión: se guarda una y la otra queda desactualizada;
 * - la misma propuesta confirmada dos veces a la vez: se aplica una vez;
 * - confirmar cambios y finalizar a la vez: gana uno y el otro se rechaza.
 *
 * Solo corre con CONCURRENCY_DB_HOST (base dedicada; migrate:fresh).
 */

use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;
use App\Models\WorkOrderRevision;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderAmendmentService;
use App\Services\Workshop\WorkOrderService;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

uses(Tests\TestCase::class)->group('mariadb');

afterEach(fn () => ccCleanup());

beforeEach(function () {
    ccFreshDatabase();

    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller Concurrencia']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => '573101111111', 'name' => 'Luis']);
    $this->mechanic2 = StoreManager::create(['store_id' => $this->store->id, 'phone' => '573103333333', 'name' => 'Ana']);
});

function amcOrder(string $plate = 'ABC123'): WorkOrder
{
    return app(WorkOrderService::class)->register(WorkOrderActor::whatsapp(test()->mechanic)->withReference("ref-{$plate}"), [
        'plate' => $plate, 'services' => [['description' => 'Aceite', 'cost' => 80000]],
    ])->order;
}

function amcPropose(StoreManager $manager, WorkOrder $order, array $changes): WorkOrderDraft
{
    return app(WorkOrderAmendmentService::class)->propose(WorkOrderActor::whatsapp($manager), $order->id, null, $changes)['draft'];
}

it('dos gestores confirman a la vez propuestas de la misma revisión: se guarda una sola y la otra queda desactualizada', function () {
    $order = amcOrder();
    $luis = amcPropose($this->mechanic, $order, [['op' => 'add_item', 'description' => 'Frenos']]);
    $ana = amcPropose($this->mechanic2, $order, [['op' => 'edit_item', 'position' => 1, 'cost' => 90000]]);

    // La prueba retiene la orden: ambos confirman y quedan esperando el mismo bloqueo.
    DB::beginTransaction();
    DB::table('work_orders')->where('id', $order->id)->lockForUpdate()->first();

    $p1 = ccWorker('amend_confirm', ['manager_id' => $this->mechanic->id, 'draft_id' => $luis->id, 'version' => $luis->version]);
    $p2 = ccWorker('amend_confirm', ['manager_id' => $this->mechanic2->id, 'draft_id' => $ana->id, 'version' => $ana->version]);
    ccAwaitLockWait($p1, count: 2);
    DB::rollBack();

    $codes = collect([ccResult($p1)['code'], ccResult($p2)['code']])->sort()->values()->all();
    $order->refresh();

    expect($codes)->toBe(['applied', 'stale_version'])
        ->and($order->revision)->toBe(1)
        ->and(WorkOrderRevision::where('work_order_id', $order->id)->count())->toBe(1)
        ->and(WorkOrderDraft::amendments()->pluck('status')->sort()->values()->all())->toBe([WorkOrderDraft::APPROVED, WorkOrderDraft::STALE]);

    // La orden quedó EXACTAMENTE como la propuesta ganadora.
    $winner = WorkOrderDraft::amendments()->where('status', WorkOrderDraft::APPROVED)->sole();
    expect(WorkOrderService::amendableSnapshot(app(WorkOrderService::class)->currentData($order)))
        ->toBe(WorkOrderService::amendableSnapshot($winner->data['result']));
});

it('la misma propuesta confirmada dos veces a la vez se aplica una sola vez (×5)', function () {
    foreach (range(1, 5) as $i) {
        $order = amcOrder("RACE{$i}A");
        $draft = amcPropose($this->mechanic, $order, [['op' => 'add_item', 'description' => "Trabajo {$i}"]]);
        $args = ['manager_id' => $this->mechanic->id, 'draft_id' => $draft->id, 'version' => $draft->version];

        [$a, $b] = ccRace('amend_confirm', $args, $args);

        expect(collect([$a['code'], $b['code']])->sort()->values()->all())->toBe(['already_applied', 'applied'])
            ->and($order->fresh()->revision)->toBe(1)
            ->and($order->fresh()->items)->toHaveCount(2)
            ->and(WorkOrderRevision::where('work_order_id', $order->id)->count())->toBe(1);
    }
});

it('confirmar cambios y finalizar a la vez: gana uno y el otro se rechaza sin escribir (×5)', function () {
    foreach (range(1, 5) as $i) {
        $order = amcOrder("RACE{$i}B");
        $draft = amcPropose($this->mechanic, $order, [['op' => 'add_item', 'description' => "Trabajo {$i}"]]);

        [$amend, $finalize] = ccRace(
            'amend_confirm',
            ['manager_id' => $this->mechanic->id, 'draft_id' => $draft->id, 'version' => $draft->version],
            ['manager_id' => $this->mechanic2->id, 'order_id' => $order->id, 'revision' => 0],
            'finalize_safe',
        );
        $order->refresh();

        $outcome = [$amend['code'], $finalize['code']];
        expect($outcome)->toBeIn([['applied', 'stale_version'], ['order_finalized', 'finalized']])
            ->and($order->revision)->toBe(1)
            ->and(WorkOrderRevision::where('work_order_id', $order->id)->count())->toBe(1);

        $outcome[0] === 'applied'
            ? expect($order->status)->toBe(WorkOrder::STATUS_OPEN)->and($order->items)->toHaveCount(2)
            : expect($order->status)->toBe(WorkOrder::STATUS_FINALIZED)->and($order->items)->toHaveCount(1)->and($draft->fresh()->status)->toBe(WorkOrderDraft::STALE);
    }
});
