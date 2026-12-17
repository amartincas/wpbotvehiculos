<?php

/*
 * Etapa 2 — ciclo de vida open / finalized de las órdenes de trabajo.
 *
 * Apertura (con o sin trabajos), modificación mientras está abierta por
 * cualquier gestor autorizado del taller, finalización explícita (exige al
 * menos un trabajo), bloqueo posterior, varias abiertas por placa con
 * selección explícita, bloqueo central del informe en órdenes abiertas
 * desde todos los puntos de entrada y migración de órdenes históricas.
 *
 * Meta y la IA están falseados (Http::fake / ScriptedAIProvider).
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Jobs\SendWorkOrderReport;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;
use App\Models\WorkOrderReportDelivery;
use App\Models\WorkOrderRevision;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\AI\Tools\WorkshopTools;
use App\Services\Workshop\ReportAuthorizationEvidence;
use App\Services\Workshop\ReportRequestResult;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderException;
use App\Services\Workshop\WorkOrderReportService;
use App\Services\Workshop\WorkOrderService;
use App\Services\Workshop\WorkshopReportHandler;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ScriptedAIProvider;

const LC_MECHANIC = '573101111111';
const LC_MECHANIC_2 = '573103333333';
const LC_OTHER_STORE = '573102222222';
const LC_CUSTOMER = '573001112233';

beforeEach(function () {
    config(['ai.agent.primary.api_key' => 'sk-test']);
    Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.lc.' . uniqid('', true)]]])]);
    approvedReportTemplate();

    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller Uno']);
    $this->otherStore = Store::factory()->subscribed()->create(['name' => 'Taller Dos']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => LC_MECHANIC, 'name' => 'Luis']);
    $this->mechanic2 = StoreManager::create(['store_id' => $this->store->id, 'phone' => LC_MECHANIC_2, 'name' => 'Ana']);
    $this->foreign = StoreManager::create(['store_id' => $this->otherStore->id, 'phone' => LC_OTHER_STORE, 'name' => 'Otro']);
    $this->actor = WorkOrderActor::whatsapp($this->mechanic);
    $this->orders = app(WorkOrderService::class);
    $this->reports = app(WorkOrderReportService::class);
});

function lcOpen(array $overrides = [], ?WorkOrderActor $actor = null, ?ReportAuthorizationEvidence $evidence = null): WorkOrder
{
    return test()->orders->register($actor ?? test()->actor, ['plate' => 'ABC123', 'customer_phone' => LC_CUSTOMER, ...$overrides], $evidence)->order;
}

function lcPress(string $phone, string $replyId): void
{
    app()->call([new ProcessWhatsAppMessage($phone, null, 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

function lcSent(string $phone): \Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === $phone)->map(fn ($p) => $p[0]->data())->values();
}

/** Ids de los botones o filas del último mensaje interactivo enviado a $phone. */
function lcLastOptions(string $phone): array
{
    $interactive = lcSent($phone)->where('type', 'interactive')->last()['interactive'] ?? [];

    return $interactive['type'] === 'list'
        ? array_column($interactive['action']['sections'][0]['rows'], 'id')
        : array_column(array_column($interactive['action']['buttons'], 'reply'), 'id');
}

function lcTool(string $phone, string $tool, array $args): array
{
    $provider = new ScriptedAIProvider('openai', ScriptedAIProvider::tool($tool, $args), ScriptedAIProvider::text('ok'));
    app()->instance(AIProviderInterface::class, $provider);
    app()->call([new ProcessWhatsAppMessage($phone, 'mensaje', 'wamid.' . uniqid('', true)), 'handle']);

    return collect(end($provider->calls)['messages'])->where('role', 'tool')->map(fn ($m) => json_decode($m['content'], true))->values()->all()[0];
}

// ── Apertura ─────────────────────────────────────────────────────────────

it('abre una orden sin trabajos: estado open, sin finalized_at y con estado explícito', function () {
    $order = lcOpen();

    expect($order->status)->toBe(WorkOrder::STATUS_OPEN)
        ->and($order->finalized_at)->toBeNull()
        ->and($order->items)->toHaveCount(0)
        ->and($order->revision)->toBe(0);
});

it('por WhatsApp una propuesta con solo la placa ya se puede abrir («Abrir orden»)', function () {
    $draft = app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'ABC123'])->draft;

    expect($draft->status)->toBe(WorkOrderDraft::PROPOSED)
        ->and(app(WorkOrderDraftService::class)->buttons($draft))->toContain('Abrir orden');

    lcPress(LC_MECHANIC, "wod:ok:{$draft->id}:{$draft->version}");

    expect(WorkOrder::sole()->only(['status', 'source_reference']))->toBe(['status' => WorkOrder::STATUS_OPEN, 'source_reference' => "draft:{$draft->id}"]);
});

it('una orden nueva sin estado explícito o con finalized_at incoherente se rechaza en el modelo', function (array $attributes) {
    $vehicle = \App\Models\Vehicle::create(['plate' => 'ZZZ999']);

    expect(fn () => WorkOrder::create(['store_id' => $this->store->id, 'vehicle_id' => $vehicle->id, 'service_date' => now()->toDateString(), 'source' => 'whatsapp', ...$attributes]))
        ->toThrow(LogicException::class);
})->with([
    'sin estado' => [[]],
    'estado vacío' => [['status' => '']],
    'estado inválido' => [['status' => 'closed']],
    'finalizada sin fecha' => [['status' => 'finalized']],
    'abierta con fecha' => [['status' => 'open', 'finalized_at' => now()]],
]);

// ── Finalización ─────────────────────────────────────────────────────────

it('finalizar sin trabajos se rechaza y la orden sigue abierta', function () {
    $order = lcOpen();

    expect(fn () => $this->orders->finalize($order, $this->actor))->toThrow(fn (WorkOrderException $e) => expect($e->errorCode)->toBe('no_items'));
    expect($order->fresh()->status)->toBe(WorkOrder::STATUS_OPEN)->and(WorkOrderRevision::count())->toBe(0);
});

it('finalizar con trabajos: estado, fecha, autor y revisión en una sola operación; ni informe ni autorización cambian', function () {
    $order = lcOpen(['services' => [['description' => 'Aceite', 'cost' => 80000]]], evidence: ReportAuthorizationEvidence::panelAction('t'));
    $authorization = $order->report_authorization_id;

    $result = $this->orders->finalize($order, WorkOrderActor::whatsapp($this->mechanic2), $order->revision);
    $order = $result->order;

    expect($result->alreadyFinalized)->toBeFalse()
        ->and($order->status)->toBe(WorkOrder::STATUS_FINALIZED)
        ->and($order->finalized_at)->not->toBeNull()
        ->and($order->finalized_by_store_manager_id)->toBe($this->mechanic2->id)
        ->and($order->revision)->toBe(1)
        ->and($order->report_authorization_id)->toBe($authorization)
        ->and($order->report_status)->toBe(WorkOrder::REPORT_PENDING)
        ->and(WorkOrderReportDelivery::count())->toBe(0)
        ->and(WorkOrderRevision::sole()->only(['revision', 'channel', 'changed_by_store_manager_id', 'changes']))->toBe([
            'revision' => 1, 'channel' => 'whatsapp', 'changed_by_store_manager_id' => $this->mechanic2->id,
            'changes' => ['status' => ['from' => 'open', 'to' => 'finalized']],
        ]);
    Http::assertNothingSent();
});

it('finalizar es idempotente y rechaza una revisión mostrada que ya cambió', function () {
    $order = lcOpen(['services' => [['description' => 'Aceite']]]);
    $this->orders->amend($order, $this->actor, 0, [['op' => 'set_mileage', 'mileage' => 1000]]);

    expect(fn () => $this->orders->finalize($order, $this->actor, 0))->toThrow(fn (WorkOrderException $e) => expect($e->errorCode)->toBe('stale_version'));

    $first = $this->orders->finalize($order, $this->actor, 1);
    $again = $this->orders->finalize($order, $this->actor, 1);

    expect($first->alreadyFinalized)->toBeFalse()
        ->and($again->alreadyFinalized)->toBeTrue()
        ->and($again->order->finalized_at->equalTo($first->order->finalized_at))->toBeTrue()
        ->and(WorkOrderRevision::count())->toBe(2);
});

it('un gestor de otro taller no puede finalizar ni modificar', function () {
    $order = lcOpen(['services' => [['description' => 'Aceite']]]);
    $foreign = WorkOrderActor::whatsapp($this->foreign);

    expect(fn () => $this->orders->finalize($order, $foreign))->toThrow(fn (WorkOrderException $e) => expect($e->errorCode)->toBe('not_found'))
        ->and(fn () => $this->orders->amend($order, $foreign, 0, [['op' => 'add_item', 'description' => 'x']]))->toThrow(fn (WorkOrderException $e) => expect($e->errorCode)->toBe('not_found'));
    expect($order->fresh()->only(['status', 'revision']))->toBe(['status' => 'open', 'revision' => 0]);
});

// ── Modificación mientras está abierta ───────────────────────────────────

it('otro gestor autorizado del mismo taller modifica una orden abierta: agrega, edita y retira trabajos con trazabilidad', function () {
    $order = lcOpen(evidence: ReportAuthorizationEvidence::panelAction('t'));
    $ana = WorkOrderActor::whatsapp($this->mechanic2);

    $order = $this->orders->amend($order, $ana, 0, [
        ['op' => 'add_item', 'description' => 'Aceite', 'cost' => 80000],
        ['op' => 'add_item', 'description' => 'Filtro'],
        ['op' => 'set_mileage', 'mileage' => 85000],
    ]);
    // Huellas de lo mostrado (etapa 3: posición + revisión + huella).
    $fp = fn (int $position) => WorkOrderService::itemFingerprint($this->orders->currentData($order)['services'][$position - 1]);
    $order = $this->orders->amend($order, $ana, 1, [['op' => 'edit_item', 'position' => 2, 'expected' => $fp(2), 'cost' => 30000], ['op' => 'remove_item', 'position' => 1, 'expected' => $fp(1)]]);

    expect($order->items->map->only(['position', 'description', 'cost'])->all())->toBe([['position' => 1, 'description' => 'Filtro', 'cost' => '30000.00']])
        ->and($order->mileage)->toBe(85000)
        ->and($order->revision)->toBe(2)
        ->and($order->created_by_store_manager_id)->toBe($this->mechanic->id)
        ->and($order->report_authorization_id)->not->toBeNull() // no cambió el teléfono
        ->and(WorkOrderRevision::orderBy('revision')->pluck('changed_by_store_manager_id')->unique()->all())->toBe([$this->mechanic2->id]);

    // Una posición referida a una revisión anterior se rechaza.
    expect(fn () => $this->orders->amend($order, $ana, 1, [['op' => 'remove_item', 'position' => 1, 'expected' => $fp(1)]]))
        ->toThrow(fn (WorkOrderException $e) => expect($e->errorCode)->toBe('stale_version'));
});

it('amend no acepta placa, cliente ni operaciones desconocidas', function () {
    $order = lcOpen();

    expect(fn () => $this->orders->amend($order, $this->actor, 0, [['op' => 'set_plate', 'plate' => 'XYZ987']]))
        ->toThrow(fn (WorkOrderException $e) => expect($e->errorCode)->toBe('invalid_operation'));
    expect($order->fresh()->vehicle->plate)->toBe('ABC123');
});

// ── Bloqueo tras finalizar ───────────────────────────────────────────────

it('una orden finalizada rechaza modificaciones ordinarias; el cliente sigue corrigiéndose e invalida la autorización', function () {
    $order = finalizeOrder(lcOpen(['services' => [['description' => 'Aceite']]], evidence: ReportAuthorizationEvidence::panelAction('t')));

    expect(fn () => $this->orders->amend($order, $this->actor, $order->revision, [['op' => 'add_item', 'description' => 'Frenos']]))
        ->toThrow(fn (WorkOrderException $e) => expect($e->errorCode)->toBe('order_finalized'));

    $order = $this->orders->updateCustomer($order, $this->actor, ['customer_phone' => '573004445566']);

    expect($order->status)->toBe(WorkOrder::STATUS_FINALIZED)
        ->and($order->items->pluck('description')->all())->toBe(['Aceite'])
        ->and($order->report_authorization_id)->toBeNull();
});

it('la corrección del panel sobre una orden finalizada la mantiene finalizada y exige trabajos', function () {
    // Solo el superadministrador corrige órdenes finalizadas (I4).
    $user = \App\Models\User::factory()->create(['store_id' => $this->store->id, 'is_super_admin' => true]);
    $order = finalizeOrder(lcOpen(['services' => [['description' => 'Aceite']]]));
    $panel = WorkOrderActor::panel($this->store, $user);

    $order = $this->orders->correct($order, $panel, ['mileage' => 99000]);
    expect($order->only(['status', 'mileage']))->toBe(['status' => WorkOrder::STATUS_FINALIZED, 'mileage' => 99000]);

    expect(fn () => $this->orders->correct($order, $panel, ['services' => []]))->toThrow(WorkOrderException::class);
});

// ── Varias órdenes abiertas por placa ────────────────────────────────────

it('se permiten varias órdenes abiertas de la misma placa, pero abrir otra exige confirmarlo', function () {
    $first = lcOpen();
    $drafts = app(WorkOrderDraftService::class);
    $draft = $drafts->propose($this->actor, ['plate' => 'ABC123'])->draft;

    expect($drafts->previewText($draft))->toContain("Ya hay orden abierta de ABC123: #{$first->id}")
        ->and($drafts->buttons($draft))->toContain('Abrir otra')->not->toContain('Abrir orden');

    expect(fn () => $drafts->approve($draft, $draft->version, $this->actor))
        ->toThrow(fn (WorkOrderException $e) => expect($e->errorCode)->toBe('open_order_exists'));
    expect(WorkOrder::count())->toBe(1);

    $second = $drafts->approve($draft, $draft->version, $this->actor, openAnother: true)->order;

    expect(WorkOrder::open()->pluck('id')->all())->toBe([$first->id, $second->id]);
});

it('órdenes abiertas de placas distintas no se avisan entre sí', function () {
    lcOpen(['plate' => 'XYZ987']);
    $draft = app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'ABC123'])->draft;

    expect(app(WorkOrderDraftService::class)->openOrdersFor($draft))->toHaveCount(0);
});

// ── Selección explícita al finalizar por WhatsApp ────────────────────────

it('con varias órdenes abiertas de la placa nunca se elige sola: se envía la lista, aunque la IA indique un número', function () {
    $a = lcOpen(['services' => [['description' => 'Aceite']]]);
    $b = lcOpen(['services' => [['description' => 'Frenos']]], WorkOrderActor::whatsapp($this->mechanic2));

    $byPlate = lcTool(LC_MECHANIC, WorkshopTools::FINALIZE_WORK_ORDER, ['plate' => 'abc 123']);
    expect($byPlate['data']['status'])->toBe('choice_sent')
        ->and(lcLastOptions(LC_MECHANIC))->toBe(["wof:s:{$a->id}:0", "wof:s:{$b->id}:0"]);

    $byId = lcTool(LC_MECHANIC, WorkshopTools::FINALIZE_WORK_ORDER, ['order_id' => $b->id]);
    expect($byId['data']['status'])->toBe('choice_sent')
        ->and(WorkOrder::open()->count())->toBe(2);

    // Elegir de la lista solo muestra la confirmación de ESA orden.
    lcPress(LC_MECHANIC, "wof:s:{$b->id}:0");
    expect(lcLastOptions(LC_MECHANIC))->toBe(["wof:y:{$b->id}:0", "wof:n:{$b->id}:0"])
        ->and(WorkOrder::open()->count())->toBe(2);

    lcPress(LC_MECHANIC, "wof:y:{$b->id}:0");

    expect($b->fresh()->status)->toBe(WorkOrder::STATUS_FINALIZED)
        ->and($a->fresh()->status)->toBe(WorkOrder::STATUS_OPEN)
        // Ana la abrió; Luis la finalizó: cualquier gestor autorizado del taller.
        ->and($b->fresh()->finalized_by_store_manager_id)->toBe($this->mechanic->id);
});

it('con una sola orden abierta se pide confirmación; sin trabajos o sin abiertas no se ofrece', function () {
    $empty = lcOpen(['plate' => 'EMP111']);
    $one = lcOpen(['plate' => 'ONE222', 'services' => [['description' => 'Aceite']]]);

    expect(lcTool(LC_MECHANIC, WorkshopTools::FINALIZE_WORK_ORDER, ['plate' => 'ONE222'])['data']['status'])->toBe('confirmation_sent')
        ->and(lcLastOptions(LC_MECHANIC))->toBe(["wof:y:{$one->id}:0", "wof:n:{$one->id}:0"])
        ->and(lcTool(LC_MECHANIC, WorkshopTools::FINALIZE_WORK_ORDER, ['plate' => 'EMP111'])['error']['code'])->toBe('no_items')
        ->and(lcTool(LC_MECHANIC, WorkshopTools::FINALIZE_WORK_ORDER, ['plate' => 'NON333'])['error']['code'])->toBe('no_open_order')
        ->and(WorkOrder::open()->count())->toBe(2);

    lcPress(LC_MECHANIC, "wof:n:{$one->id}:0");
    expect($one->fresh()->status)->toBe(WorkOrder::STATUS_OPEN);
});

it('el botón de finalizar se rechaza a un gestor de otro taller y a un gestor desactivado', function () {
    $order = lcOpen(['services' => [['description' => 'Aceite']]]);

    lcPress(LC_OTHER_STORE, "wof:y:{$order->id}:0");
    $this->mechanic2->update(['is_active' => false]);
    lcPress(LC_MECHANIC_2, "wof:y:{$order->id}:0");

    expect($order->fresh()->status)->toBe(WorkOrder::STATUS_OPEN)
        ->and(lcSent(LC_OTHER_STORE)->last()['text']['body'])->toContain('ya no está disponible');
});

it('un botón «Finalizar» con una revisión vieja no finaliza: muestra el resumen vigente', function () {
    $order = lcOpen(['services' => [['description' => 'Aceite']]]);
    $this->orders->amend($order, $this->actor, 0, [['op' => 'add_item', 'description' => 'Filtro']]);

    lcPress(LC_MECHANIC, "wof:y:{$order->id}:0");

    expect($order->fresh()->status)->toBe(WorkOrder::STATUS_OPEN)
        ->and(lcLastOptions(LC_MECHANIC))->toBe(["wof:y:{$order->id}:1", "wof:n:{$order->id}:1"]);
});

// ── Ningún informe con la orden abierta ──────────────────────────────────

it('el servicio de informes bloquea centralmente una orden abierta (envío y reenvío) sin crear entregas', function () {
    $order = lcOpen(['services' => [['description' => 'Aceite']]], evidence: ReportAuthorizationEvidence::panelAction('t'));

    expect($this->reports->request($order, $this->actor)->code)->toBe(ReportRequestResult::ORDER_OPEN)
        ->and($this->reports->request($order, $this->actor, WorkOrderReportService::MODE_RESEND, 'k:1')->code)->toBe(ReportRequestResult::ORDER_OPEN)
        ->and($this->reports->request($order, WorkOrderActor::panel($this->store, \App\Models\User::factory()->create(['store_id' => $this->store->id])))->code)->toBe(ReportRequestResult::ORDER_OPEN)
        ->and(WorkOrderReportDelivery::count())->toBe(0);
    Http::assertNothingSent();
});

it('desde WhatsApp: «Autorizó el envío», el botón de envío y la herramienta de la IA no envían con la orden abierta', function () {
    $order = lcOpen(['services' => [['description' => 'Aceite']]]);

    lcPress(LC_MECHANIC, "woa:yes:{$order->id}:" . LC_CUSTOMER);
    expect($order->fresh()->report_authorization_id)->not->toBeNull()
        ->and(lcSent(LC_MECHANIC)->where('type', 'text')->last()['text']['body'])->toContain('el informe solo se envía cuando la orden esté finalizada');

    lcPress(LC_MECHANIC, WorkshopReportHandler::PREFIX . "s:{$order->id}:0:abcdefabcdef");
    expect(lcSent(LC_MECHANIC)->where('type', 'text')->last()['text']['body'])->toContain('sigue abierta');

    $tool = lcTool(LC_MECHANIC, WorkshopTools::SEND_REPORT, ['order_id' => $order->id]);
    expect($tool['error']['code'])->toBe(ReportRequestResult::ORDER_OPEN);

    // Ofrecer el botón de reenvío con la orden abierta solo informa.
    lcTool(LC_MECHANIC, WorkshopTools::SEND_REPORT, ['order_id' => $order->id, 'resend' => true]);

    expect(WorkOrderReportDelivery::count())->toBe(0)
        ->and(lcSent(LC_CUSTOMER))->toHaveCount(0)
        ->and(collect(lcSent(LC_MECHANIC))->where('type', 'interactive')->pluck('interactive.action.buttons.0.reply.id')->filter(fn ($id) => str_starts_with((string) $id, 'wor:'))->all())->toBe([]);
});

it('desde el panel no se ofrece el envío con la orden abierta', function () {
    $user = \App\Models\User::factory()->create(['store_id' => $this->store->id]);
    $this->actingAs($user);
    $order = lcOpen(['services' => [['description' => 'Aceite']]], evidence: ReportAuthorizationEvidence::panelAction('t'));

    \Livewire\Livewire::test(\App\Filament\Resources\WorkOrders\Pages\ListWorkOrders::class)
        ->assertActionHidden(\Filament\Actions\Testing\TestAction::make('send_report')->table($order))
        ->assertActionHidden(\Filament\Actions\Testing\TestAction::make('resend_report')->table($order));
});

it('segunda barrera: un job con la orden no finalizada no envía nada', function () {
    Queue::fake();
    $order = finalizeOrder(lcOpen(['services' => [['description' => 'Aceite']]], evidence: ReportAuthorizationEvidence::panelAction('t')));
    $delivery = $this->reports->request($order, $this->actor)->delivery;

    // Estado anómalo forzado en BD (no hay reapertura en el código).
    DB::table('work_orders')->where('id', $order->id)->update(['status' => 'open', 'finalized_at' => null]);
    app()->call([new SendWorkOrderReport($delivery->id), 'handle']);

    expect($delivery->fresh()->only(['status', 'error_code', 'attempted_at']))->toBe(['status' => 'failed', 'error_code' => WorkOrderReportDelivery::ERROR_ORDER_OPEN, 'attempted_at' => null]);
    Http::assertNothingSent();
});

it('compatibilidad con la etapa 1: la autorización declarada con la orden abierta sobrevive a cambios y a la finalización, y el informe sale una vez', function () {
    $order = lcOpen(evidence: ReportAuthorizationEvidence::panelAction('t'));
    $order = $this->orders->amend($order, $this->actor, 0, [['op' => 'add_item', 'description' => 'Aceite', 'cost' => 80000]]);
    $order = $this->orders->finalize($order, $this->actor, 1)->order;

    $result = $this->reports->request($order, $this->actor, WorkOrderReportService::MODE_SEND, 'k:final');

    expect($result->ok())->toBeTrue()
        ->and($result->delivery->fresh()->order_revision)->toBe(2)
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT)
        ->and($this->reports->request($order, $this->actor)->code)->toBe(ReportRequestResult::ALREADY_SENT);
});

// ── Consultas ────────────────────────────────────────────────────────────

it('find_work_orders filtra por estado y devuelve el estado de cada orden', function () {
    $open = lcOpen(['plate' => 'OPN111']);
    $done = finalizeOrder(lcOpen(['plate' => 'FIN222', 'services' => [['description' => 'x']]]));

    $result = lcTool(LC_MECHANIC, WorkshopTools::FIND_WORK_ORDERS, ['status' => 'open']);

    expect(array_column($result['data']['orders'], 'order_id'))->toBe([$open->id])
        ->and($result['data']['orders'][0]['status'])->toBe('open')
        ->and(lcTool(LC_MECHANIC, WorkshopTools::FIND_WORK_ORDERS, ['status' => 'finalized'])['data']['orders'][0]['order_id'])->toBe($done->id)
        ->and(lcTool(LC_MECHANIC, WorkshopTools::FIND_WORK_ORDERS, ['status' => 'closed'])['error']['code'])->toBe('invalid_filters');
});

// ── Migración de órdenes históricas (M2a → M2b) ─────────────────────────

describe('migración M2a/M2b (SQLite)', function () {
    beforeEach(function () {
        $this->m2a = require database_path('migrations/2026_12_15_000002_add_status_to_work_orders.php');
        $this->m2b = require database_path('migrations/2026_12_15_000003_close_work_order_status.php');
        $this->vehicle = \App\Models\Vehicle::create(['plate' => 'HIS001']);
    });

    function lcLegacyRow(array $extra = []): int
    {
        return DB::table('work_orders')->insertGetId([
            'store_id' => test()->store->id, 'vehicle_id' => test()->vehicle->id, 'service_date' => '2026-12-01',
            'source' => 'whatsapp', 'report_status' => 'pending', 'revision' => 0,
            'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00', ...$extra,
        ]);
    }

    it('las órdenes históricas quedan finalized con finalized_at = created_at y finalized_by NULL', function () {
        $this->m2b->down();
        $this->m2a->down();
        $before = lcLegacyRow();

        $this->m2a->up();
        // Código anterior entre M2a y M2b: no menciona status (DEFAULT transitorio).
        $between = lcLegacyRow(['created_at' => '2026-12-02 08:30:00']);
        expect(DB::table('work_orders')->where('id', $between)->value('status'))->toBe('finalized')
            ->and(DB::table('work_orders')->where('id', $between)->value('finalized_at'))->toBeNull();

        $this->m2b->up();

        $rows = DB::table('work_orders')->whereIn('id', [$before, $between])->orderBy('id')->get(['status', 'finalized_at', 'created_at', 'finalized_by_store_manager_id', 'finalized_by_user_id']);
        expect($rows->pluck('status')->all())->toBe(['finalized', 'finalized'])
            ->and($rows->map(fn ($r) => $r->finalized_at === $r->created_at)->all())->toBe([true, true])
            ->and($rows->pluck('finalized_by_store_manager_id')->filter()->all())->toBe([])
            ->and($rows->pluck('finalized_by_user_id')->filter()->all())->toBe([]);
    });

    it('M2b aborta sin tocar el esquema si hay datos incoherentes', function (array $row) {
        $this->m2b->down();
        lcLegacyRow($row);

        expect(fn () => $this->m2b->up())->toThrow(RuntimeException::class, 'M2b abortada');

        // Sigue como en M2a: status admite NULL y conserva el default transitorio.
        $status = collect(Schema::getColumns('work_orders'))->firstWhere('name', 'status');
        expect($status['nullable'])->toBeTrue()
            ->and((string) $status['default'])->toContain('finalized');
    })->with([
        'abierta con fecha' => [['status' => 'open', 'finalized_at' => '2026-12-01 11:00:00']],
        'estado NULL' => [['status' => null]],
        'estado desconocido' => [['status' => 'closed']],
    ]);

    it('tras M2b status es NOT NULL sin default: una inserción sin estado falla', function () {
        $status = collect(Schema::getColumns('work_orders'))->firstWhere('name', 'status');

        expect($status['nullable'])->toBeFalse()
            ->and($status['default'])->toBeNull()
            ->and(fn () => lcLegacyRow())->toThrow(\Illuminate\Database\QueryException::class);
    });
});
