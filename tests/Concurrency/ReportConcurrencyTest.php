<?php

/*
 * Concurrencia REAL sobre MariaDB (REPEATABLE READ, InnoDB): procesos PHP
 * independientes (tests/Concurrency/worker.php), cada uno con su conexión.
 *
 * Solo corre con CONCURRENCY_DB_HOST definido (base de pruebas dedicada;
 * se ejecuta migrate:fresh en ella). Nunca apuntar a producción.
 *
 *   CONCURRENCY_DB_HOST=127.0.0.1 CONCURRENCY_DB_PORT=3307 \
 *   php artisan test tests/Concurrency --group=mariadb
 *
 * Http::fake en los workers: nada de esto prueba la integración con Meta.
 */

use App\Jobs\SendWorkOrderReport;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WorkOrder;
use App\Models\WorkOrderReportDelivery;
use App\Services\Identity\ConsentService;
use App\Services\Identity\IdentityService;
use App\Services\Workshop\ReportAuthorizationEvidence;
use App\Services\Workshop\ReportRequestResult;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderReportService;
use App\Services\Workshop\WorkOrderService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Concurrency\ConcurrencyDb;

require_once __DIR__ . '/helpers.php';

uses(Tests\TestCase::class)->group('mariadb');

afterEach(fn () => ccCleanup());

const CC_CUSTOMER = '573001112233';
const CC_MECHANIC = '573101111111';

beforeEach(function () {
    ccFreshDatabase();

    approvedReportTemplate();
    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller Concurrencia']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => CC_MECHANIC, 'name' => 'Mecánico']);
    $this->actor = WorkOrderActor::whatsapp($this->mechanic);
    $this->order = app(WorkOrderService::class)->finalize(app(WorkOrderService::class)->register($this->actor, [
        'plate' => 'QES443',
        'services' => [['description' => 'Cambio de aceite', 'cost' => 85000]],
        'customer_phone' => CC_CUSTOMER,
    ], ReportAuthorizationEvidence::panelAction('test'))->order, $this->actor)->order;
});


function ccQueuedDelivery(): WorkOrderReportDelivery
{
    $result = app(WorkOrderReportService::class)->request(test()->order, test()->actor, WorkOrderReportService::MODE_SEND, 'cc:setup');
    expect($result->code)->toBe(ReportRequestResult::QUEUED);

    // T1 en este proceso: la entrega queda reservada; el worker ejecuta T2.
    expect((new SendWorkOrderReport($result->delivery->id))->claim())->toBeTrue();

    return $result->delivery->fresh();
}

function ccContactId(): int
{
    return app(IdentityService::class)->contactFor(CC_CUSTOMER)->id;
}

// (a) ────────────────────────────────────────────────────────────────────

it('(a) la misma clave en dos procesos simultáneos crea una sola entrega', function () {
    $args = ['order_id' => $this->order->id, 'manager_id' => $this->mechanic->id, 'key' => 'wor:mismo-nonce'];
    [$r1, $r2] = ccRace('request', $args, $args);

    $codes = [$r1['code'] ?? $r1, $r2['code'] ?? $r2];
    sort($codes);

    expect($codes)->toBe([ReportRequestResult::DUPLICATE_REQUEST, ReportRequestResult::QUEUED])
        ->and($r1['delivery_id'])->toBe($r2['delivery_id'])
        ->and(WorkOrderReportDelivery::withoutGlobalScope('store')->count())->toBe(1)
        ->and(WorkOrderReportDelivery::withoutGlobalScope('store')->value('request_key'))->toBe('wor:mismo-nonce');
});

// (b) ────────────────────────────────────────────────────────────────────

it('(b) claves distintas en dos procesos simultáneos: una entrega y la otra queda en curso', function () {
    $base = ['order_id' => $this->order->id, 'manager_id' => $this->mechanic->id];
    [$r1, $r2] = ccRace('request', [...$base, 'key' => 'wor:nonce-1'], [...$base, 'key' => 'wor:nonce-2']);

    $codes = [$r1['code'] ?? $r1, $r2['code'] ?? $r2];
    sort($codes);

    expect($codes)->toBe([ReportRequestResult::IN_PROGRESS, ReportRequestResult::QUEUED])
        ->and(WorkOrderReportDelivery::withoutGlobalScope('store')->count())->toBe(1);
});

// (c) ────────────────────────────────────────────────────────────────────

it('(c) T2 espera la revocación en curso y, al confirmarse, no envía', function () {
    $delivery = ccQueuedDelivery();

    DB::beginTransaction();
    Contact::whereKey(ccContactId())->lockForUpdate()->first();
    app(ConsentService::class)->revoke(CC_CUSTOMER, ContactConsent::PURPOSE_WORK_NOTIFICATIONS, ContactConsent::SOURCE_WHATSAPP);

    $worker = ccWorker('gate', ['delivery_id' => $delivery->id]);
    ccAwaitLockWait($worker);
    DB::commit();

    $result = ccResult($worker);

    expect($result['status'])->toBe(WorkOrderReportDelivery::FAILED)
        ->and($result['error_code'])->toBe(WorkOrderReportDelivery::ERROR_NOT_AUTHORIZED)
        ->and($result['attempted_at'])->toBeNull()
        ->and($result['http'])->toBe(0);
});

it('(c) control: sin revocación, el mismo T2 en otro proceso sí envía', function () {
    $delivery = ccQueuedDelivery();

    $result = ccResult(ccWorker('gate', ['delivery_id' => $delivery->id]));

    expect($result['status'])->toBe(WorkOrderReportDelivery::SENT)
        ->and($result['attempted_at'])->not->toBeNull()
        ->and($result['http'])->toBe(1);
});

// (d) ────────────────────────────────────────────────────────────────────

it('(d) una revocación espera a un T2 que tiene bloqueado el contacto', function () {
    DB::beginTransaction();
    Contact::whereKey(ccContactId())->lockForUpdate()->first();

    $worker = ccWorker('revoke', ['phone' => CC_CUSTOMER]);
    ccAwaitLockWait($worker);

    // Mientras T2 tiene el bloqueo, la revocación no existe aún.
    expect(ContactConsent::where('contact_id', ccContactId())->where('granted', false)->sharedLock()->count())->toBe(0);
    DB::commit();

    $result = ccResult($worker);

    expect($result)->toHaveKey('consent_id')
        ->and(app(ConsentService::class)->latestForContact(ccContactId(), ContactConsent::PURPOSE_WORK_NOTIFICATIONS)?->granted)->toBeFalse();
});

// (e) ────────────────────────────────────────────────────────────────────

it('(e) en REPEATABLE READ la lectura normal no ve una revocación posterior y la bloqueante sí', function () {
    $contactId = ccContactId();
    $count = fn (bool $locking) => ContactConsent::where('contact_id', $contactId)
        ->where('purpose', ContactConsent::PURPOSE_WORK_NOTIFICATIONS)
        ->when($locking, fn ($q) => $q->sharedLock())
        ->count();

    DB::beginTransaction();
    $before = $count(false); // fija la instantánea de esta transacción

    $result = ccResult(ccWorker('revoke', ['phone' => CC_CUSTOMER])); // otro proceso confirma
    expect($result)->toHaveKey('consent_id');

    $plain = $count(false);
    $locking = $count(true);
    DB::commit();

    expect($plain)->toBe($before)          // instantánea: no la ve
        ->and($locking)->toBe($before + 1); // lectura bloqueante: la ve
});

// (f) ────────────────────────────────────────────────────────────────────

it('(f) un job lento tras T1 compite con la conciliación: gana quien bloquea la orden primero y no hay envío', function () {
    $delivery = ccQueuedDelivery();
    $delivery->forceFill(['authorized_at' => now()->subMinutes(WorkOrderReportService::STALE_AFTER_MINUTES + 1)])->save();

    DB::beginTransaction();
    WorkOrder::withoutGlobalScope('store')->lockForUpdate()->find($this->order->id);

    $worker = ccWorker('gate', ['delivery_id' => $delivery->id]);
    ccAwaitLockWait($worker);

    WorkOrderReportService::syncReportStatus($this->order->id); // concilia: interrumpida antes de enviar
    DB::commit();

    $result = ccResult($worker);

    expect($result['status'])->toBe(WorkOrderReportDelivery::FAILED)
        ->and($result['error_code'])->toBe(WorkOrderReportDelivery::ERROR_INTERRUPTED)
        ->and($result['attempted_at'])->toBeNull()
        ->and($result['http'])->toBe(0)
        ->and($this->order->fresh()->report_status)->toBe(WorkOrder::REPORT_FAILED);
});

it('(f) si el job confirma T2 primero, la conciliación posterior no lo marca como interrumpido', function () {
    $delivery = ccQueuedDelivery();
    $delivery->forceFill(['authorized_at' => now()->subMinutes(WorkOrderReportService::STALE_AFTER_MINUTES + 1)])->save();

    $result = ccResult(ccWorker('gate', ['delivery_id' => $delivery->id]));
    WorkOrderReportService::syncReportStatus($this->order->id);

    expect($result['status'])->toBe(WorkOrderReportDelivery::SENT)
        ->and($result['http'])->toBe(1)
        ->and($delivery->fresh()->status)->toBe(WorkOrderReportDelivery::SENT)
        ->and($this->order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT);
});
