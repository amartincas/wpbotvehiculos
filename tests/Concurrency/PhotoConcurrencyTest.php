<?php

/*
 * Fotografías de órdenes sobre MariaDB REAL (REPEATABLE READ, InnoDB), con
 * procesos PHP independientes (worker.php):
 * - dos gestores asociando a la vez la misma foto (misma orden y órdenes
 *   distintas de la misma placa);
 * - asociar / retirar mientras otro gestor finaliza la orden;
 * - vencimiento concurrente con una asociación;
 * - el mismo mensaje registrado a la vez dos veces (índice único).
 *
 * Solo corre con CONCURRENCY_DB_HOST (base dedicada; migrate:fresh).
 */

use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WorkOrder;
use App\Models\WorkOrderPhoto;
use App\Models\WorkOrderPhotoEvent;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderPhotoService;
use App\Services\Workshop\WorkOrderService;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

uses(Tests\TestCase::class)->group('mariadb');

afterEach(fn () => ccCleanup());

beforeEach(function () {
    ccFreshDatabase();

    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller Fotos Concurrencia']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => '573105555551', 'name' => 'Luis']);
    $this->mechanic2 = StoreManager::create(['store_id' => $this->store->id, 'phone' => '573105555552', 'name' => 'Ana']);
});

function pcOrder(string $plate = 'ABC123'): WorkOrder
{
    return app(WorkOrderService::class)->register(WorkOrderActor::whatsapp(test()->mechanic), ['plate' => $plate, 'services' => [['description' => 'Frenos']]])->order;
}

function pcPhoto(string $plate = 'ABC123', ?string $wamid = null): WorkOrderPhoto
{
    return app(WorkOrderPhotoService::class)->receive(test()->store, test()->mechanic, test()->mechanic->phone, $wamid ?? 'wamid.pc.' . uniqid('', true), 'mid1', $plate, 'image/png', 68, 'work_order_photos/x.png')['photo'];
}

function pcAttachedEvents(WorkOrderPhoto $photo): int
{
    return WorkOrderPhotoEvent::where('work_order_photo_id', $photo->id)->where('action', WorkOrderPhotoEvent::ATTACHED)->count();
}

it('dos gestores que esperan a la vez el bloqueo para asociar la misma foto: una sola asociación', function () {
    $order = pcOrder();
    $photo = pcPhoto();

    DB::beginTransaction();
    WorkOrder::withoutGlobalScope('store')->lockForUpdate()->find($order->id);

    $p1 = ccWorker('photo_attach', ['photo_id' => $photo->id, 'order_id' => $order->id, 'manager_id' => $this->mechanic->id]);
    $p2 = ccWorker('photo_attach', ['photo_id' => $photo->id, 'order_id' => $order->id, 'manager_id' => $this->mechanic2->id]);
    ccAwaitLockWait($p1, count: 2);
    DB::commit();

    $codes = [ccResult($p1)['code'], ccResult($p2)['code']];
    sort($codes);

    expect($codes)->toBe(['already_attached', 'attached'])
        ->and($photo->fresh()->only(['status', 'work_order_id']))->toBe(['status' => WorkOrderPhoto::STATUS_ATTACHED, 'work_order_id' => $order->id])
        ->and(pcAttachedEvents($photo))->toBe(1);
});

it('carrera libre repetida: dos gestores asocian la misma foto a dos órdenes abiertas distintas de la placa; gana uno solo', function () {
    foreach (range(1, 5) as $i) {
        $plate = 'RAC00' . $i;
        $a = pcOrder($plate);
        $b = pcOrder($plate);
        $photo = pcPhoto($plate);

        [$r1, $r2] = ccRace('photo_attach',
            ['photo_id' => $photo->id, 'order_id' => $a->id, 'manager_id' => $this->mechanic->id],
            ['photo_id' => $photo->id, 'order_id' => $b->id, 'manager_id' => $this->mechanic2->id]);
        $codes = [$r1['code'] ?? $r1, $r2['code'] ?? $r2];
        sort($codes);
        $winner = $r1['code'] === 'attached' ? $a->id : $b->id;

        expect($codes)->toBe(['already_attached', 'attached'])
            ->and($photo->fresh()->only(['status', 'work_order_id']))->toBe(['status' => WorkOrderPhoto::STATUS_ATTACHED, 'work_order_id' => $winner])
            ->and(pcAttachedEvents($photo))->toBe(1);
    }
});

it('asociar mientras otro gestor finaliza: o se asocia antes de finalizar, o se rechaza; nunca después', function () {
    foreach (range(1, 5) as $i) {
        $order = pcOrder('FIN00' . $i);
        $photo = pcPhoto('FIN00' . $i);

        [$attach, $finalize] = ccRace('photo_attach',
            ['photo_id' => $photo->id, 'order_id' => $order->id, 'manager_id' => $this->mechanic->id],
            ['order_id' => $order->id, 'manager_id' => $this->mechanic2->id], 'finalize_safe');

        $photo->refresh();
        $order->refresh();

        expect($finalize['code'])->toBe('finalized')
            ->and($order->status)->toBe(WorkOrder::STATUS_FINALIZED)
            ->and($attach['code'])->toBeIn(['attached', 'order_not_open']);

        $attach['code'] === 'attached'
            ? expect($photo->status)->toBe(WorkOrderPhoto::STATUS_ATTACHED)->and($photo->attached_at->lte($order->finalized_at))->toBeTrue()
            : expect($photo->only(['status', 'work_order_id']))->toBe(['status' => WorkOrderPhoto::STATUS_PENDING, 'work_order_id' => null]);
    }
});

it('retirar mientras otro gestor finaliza: o se retira antes de finalizar, o se rechaza', function () {
    foreach (range(1, 5) as $i) {
        $order = pcOrder('DET00' . $i);
        $photo = pcPhoto('DET00' . $i);
        app(WorkOrderPhotoService::class)->attach($photo->id, $order->id, 'b', $this->mechanic);

        [$detach, $finalize] = ccRace('photo_detach',
            ['photo_id' => $photo->id, 'order_id' => $order->id, 'manager_id' => $this->mechanic->id],
            ['order_id' => $order->id, 'manager_id' => $this->mechanic2->id], 'finalize_safe');

        $photo->refresh();

        expect($finalize['code'])->toBe('finalized')
            ->and($detach['code'])->toBeIn(['detached', 'order_not_open']);

        $detach['code'] === 'detached'
            ? expect($photo->only(['status', 'work_order_id']))->toBe(['status' => WorkOrderPhoto::STATUS_PENDING, 'work_order_id' => null])
            : expect($photo->only(['status', 'work_order_id']))->toBe(['status' => WorkOrderPhoto::STATUS_ATTACHED, 'work_order_id' => $order->id]);
    }
});

it('vencimiento concurrente con una asociación: la foto termina asociada o vencida, nunca las dos cosas', function () {
    foreach (range(1, 5) as $i) {
        $order = pcOrder('EXP00' . $i);
        $photo = pcPhoto('EXP00' . $i);
        DB::table('work_order_photos')->where('id', $photo->id)->update(['pending_since' => now()->subDays(WorkOrderPhotoService::pendingDays() + 1)]);

        [$attach, $prune] = ccRace('photo_attach',
            ['photo_id' => $photo->id, 'order_id' => $order->id, 'manager_id' => $this->mechanic->id],
            [], 'photo_prune');

        $photo->refresh();
        $events = WorkOrderPhotoEvent::where('work_order_photo_id', $photo->id)->pluck('action')->all();

        expect($prune['code'])->toBe('pruned');

        $attach['code'] === 'attached'
            ? expect([$photo->status, $prune['expired'], $events])->toBe([WorkOrderPhoto::STATUS_ATTACHED, 0, [WorkOrderPhotoEvent::RECEIVED, WorkOrderPhotoEvent::ATTACHED]])
            : expect([$attach['code'], $photo->status, $prune['expired'], $events])->toBe(['photo_expired', WorkOrderPhoto::STATUS_EXPIRED, 1, [WorkOrderPhotoEvent::RECEIVED, WorkOrderPhotoEvent::EXPIRED]]);
    }
});

it('el mismo mensaje registrado a la vez por dos procesos crea una sola foto (índice único)', function () {
    foreach (range(1, 5) as $i) {
        $args = ['manager_id' => $this->mechanic->id, 'wamid' => "wamid.dup.{$i}", 'caption' => 'ABC123'];

        [$r1, $r2] = ccRace('photo_receive', $args, $args);
        $codes = [$r1['code'] ?? $r1, $r2['code'] ?? $r2];
        sort($codes);

        expect($codes)->toBe(['duplicate', 'stored'])
            ->and(WorkOrderPhoto::where('wamid', "wamid.dup.{$i}")->count())->toBe(1);
    }
});
