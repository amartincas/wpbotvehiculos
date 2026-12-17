<?php

/*
 * E1 — edición de propuestas, contactos y continuidad de trabajos.
 *
 * H-04 la ÚNICA propuesta pendiente con vista previa acepta una corrección
 *      por mensaje (sin «Corregir»), con versión nueva y vista previa nueva;
 *      con varias pendientes no se cambia ninguna (aclaración).
 * H-05 asignar un contacto a una propuesta que pidió el teléfono: el nombre
 *      acompaña al teléfono (dato relacionado) y no se rechaza; un nombre ya
 *      registrado tiene prioridad sobre el de la tarjeta.
 * H-07 trabajos para agregar sin orden abierta: no se guarda nada, se
 *      devuelven los trabajos recibidos y se ofrece una propuesta nueva.
 *
 * Meta y la IA están falseados (Http::fake / ScriptedAIProvider).
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\AI\Tools\WorkshopTools;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderService;
use App\Services\Workshop\WorkshopContactHandler;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScriptedAIProvider;

const E1_MECHANIC = '573108888881';

beforeEach(function () {
    config(['services.whatsapp.graph_version' => 'v20.0', 'ai.agent.primary.api_key' => 'sk-test']);
    Http::fake(fn () => Http::response(['messages' => [['id' => 'wamid.e1.' . uniqid('', true)]]]));

    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller E1']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => E1_MECHANIC, 'name' => 'Luis']);
    $this->actor = WorkOrderActor::whatsapp($this->mechanic);
});

/** Mensaje del mecánico procesado por la IA con un guion; devuelve el proveedor. */
function e1Agent(string $text, array $script): ScriptedAIProvider
{
    $provider = new ScriptedAIProvider('openai', ...$script);
    app()->instance(AIProviderInterface::class, $provider);
    app()->call([new ProcessWhatsAppMessage(E1_MECHANIC, $text, 'wamid.' . uniqid('', true)), 'handle']);

    return $provider;
}

function e1Press(string $replyId): void
{
    app()->call([new ProcessWhatsAppMessage(E1_MECHANIC, 'opción', 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

function e1Share(?string $name, string $phone): void
{
    $contact = ['name' => $name ? ['formatted_name' => $name] : [], 'phones' => [['phone' => $phone]]];
    app()->call([new ProcessWhatsAppMessage(E1_MECHANIC, null, 'wamid.' . uniqid('', true), 'contacts', null, null, null, WorkshopContactHandler::sanitize([$contact])), 'handle']);
}

function e1Sent(): Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/messages') && ($r->data()['to'] ?? null) === E1_MECHANIC)
        ->map(fn ($p) => $p[0]->data())->values();
}

function e1Body(array $m): string
{
    return $m['type'] === 'interactive' ? $m['interactive']['body']['text'] : ($m['text']['body'] ?? '');
}

function e1Options(array $m): array
{
    $i = $m['interactive'];

    return $i['type'] === 'list'
        ? array_column($i['action']['sections'][0]['rows'], 'id')
        : array_column(array_column($i['action']['buttons'], 'reply'), 'id');
}

function e1ToolResults(ScriptedAIProvider $provider): array
{
    return collect(end($provider->calls)['messages'])->where('role', 'tool')->map(fn ($m) => json_decode($m['content'], true))->values()->all();
}

// ── H-04 ─────────────────────────────────────────────────────────────────

it('H-04: la única propuesta pendiente acepta una corrección por mensaje sin «Corregir»: versión nueva, vista previa nueva y solo se abre con su botón', function () {
    e1Agent('HSZ039 frenos 30 mil', [
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'plate' => 'HSZ039', 'services' => [['description' => 'Frenos', 'cost' => 30000]]]),
        ScriptedAIProvider::text('ok'),
    ]);
    $draft = WorkOrderDraft::sole();
    $before = e1Sent()->count();

    $provider = e1Agent('no, los frenos eran 40 mil', [
        ScriptedAIProvider::tool(WorkshopTools::UPDATE_DRAFT, ['draft_id' => $draft->id, 'version' => 1, 'services' => [['description' => 'Frenos', 'cost' => 40000]]]),
        ScriptedAIProvider::text('Listo, corregí la propuesta.'),
    ]);

    // El estado que ve la IA la marca EN FOCO y que acepta correcciones por mensaje.
    $system = end($provider->calls)['messages'][0]['content'];
    $turn = e1Sent()->slice($before)->values();

    expect($system)->toContain("draft_id={$draft->id}, version=1 [EN FOCO]")->toContain('acepta correcciones inequívocas por mensaje')
        ->and($draft->fresh()->only(['status', 'version']))->toBe(['status' => WorkOrderDraft::PROPOSED, 'version' => 2])
        ->and($turn)->toHaveCount(1)
        ->and(e1Body($turn[0]))->toContain('versión 2')->toContain('Total: $40.000')
        ->and(e1Options($turn[0])[0])->toBe("wod:ok:{$draft->id}:2")
        ->and(WorkOrder::count())->toBe(0);

    // El botón de la versión anterior ya no abre nada; el vigente abre la orden corregida.
    e1Press("wod:ok:{$draft->id}:1");
    expect(WorkOrder::count())->toBe(0);

    e1Press("wod:ok:{$draft->id}:2");
    expect((float) WorkOrder::sole()->items->sole()->cost)->toBe(40000.0);
});

it('H-04: una corrección por mensaje con una versión anterior se rechaza (control de versiones) y se reenvía la vigente', function () {
    $draft = app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'HSZ039', 'services' => [['description' => 'Frenos']]])->draft;
    app(WorkOrderDraftService::class)->revise($draft, 1, $this->actor, ['mileage' => 1000]);

    $provider = e1Agent('ponle 90 mil km', [
        ScriptedAIProvider::tool(WorkshopTools::UPDATE_DRAFT, ['draft_id' => $draft->id, 'version' => 1, 'mileage' => 90000]),
        ScriptedAIProvider::text('ok'),
    ]);

    expect(e1ToolResults($provider)[0]['error']['code'])->toBe('stale_version')
        ->and($draft->fresh()->only(['version']))->toBe(['version' => 2])
        ->and($draft->fresh()->data['mileage'])->toBe(1000)
        ->and(e1Options(e1Sent()->last())[0])->toBe("wod:ok:{$draft->id}:2");
});

it('H-04: con varias propuestas pendientes ninguna está en foco: la corrección por mensaje no cambia nada y pide aclarar cuál', function () {
    $drafts = app(WorkOrderDraftService::class);
    $a = $drafts->propose($this->actor, ['plate' => 'HSZ039', 'services' => [['description' => 'Frenos']]])->draft;
    $b = $drafts->propose($this->actor, ['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]])->draft;

    $provider = e1Agent('quítale los frenos', [
        ScriptedAIProvider::tool(WorkshopTools::UPDATE_DRAFT, ['draft_id' => $a->id, 'version' => 1, 'services' => []]),
        ScriptedAIProvider::text('¿A cuál propuesta te refieres?'),
    ]);

    $error = e1ToolResults($provider)[0]['error'];

    expect($drafts->focusFor($this->actor))->toBeNull()
        ->and($error['code'])->toBe('not_in_focus')->and($error['message'])->toContain('pregunta al mecánico cuál')
        ->and(end($provider->calls)['messages'][0]['content'])->toContain('Ninguna está EN FOCO')
        ->and([$a->fresh()->version, $b->fresh()->version])->toBe([1, 1])
        ->and(e1Body(e1Sent()->last()))->toBe('¿A cuál propuesta te refieres?');
});

// ── H-05 ─────────────────────────────────────────────────────────────────

it('H-05: un contacto asignado a una propuesta que pidió el teléfono guarda teléfono y nombre (relacionados) sin rechazo', function () {
    $draft = app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'HSZ039', 'customer_phone' => '123'])->draft;
    expect($draft->status)->toBe(WorkOrderDraft::COLLECTING)
        ->and(app(WorkOrderDraftService::class)->requestedFields($draft, $this->store))->toBe(['customer_phone']);

    e1Share('Erika Díaz', '+57 300 784 0549');
    e1Press(collect(e1Options(e1Sent()->last()))->first(fn ($id) => str_contains($id, ":d{$draft->id}:")));
    // Ya tenía un teléfono (inválido): se confirma el reemplazo.
    e1Press(collect(e1Options(e1Sent()->last()))->first(fn ($id) => str_starts_with($id, 'woc:c:')));

    $fresh = $draft->fresh();
    expect($fresh->data['customer_phone'])->toBe('573007840549')
        ->and($fresh->data['customer_name'])->toBe('Erika Díaz')
        ->and($fresh->status)->toBe(WorkOrderDraft::PROPOSED)
        ->and(e1Sent()->map(fn ($m) => e1Body($m))->implode("\n"))->toContain('asignado a la propuesta')->not->toContain('Solo se pueden completar los datos pedidos');
});

it('H-05: por mensaje, cuando se pidió el teléfono también se acepta el nombre que lo acompaña; otros campos no pedidos se siguen rechazando', function () {
    $drafts = app(WorkOrderDraftService::class);
    $draft = $drafts->propose($this->actor, ['plate' => 'HSZ039', 'customer_phone' => '123'])->draft;

    $proposal = $drafts->revise($draft, 1, $this->actor, ['customer_phone' => '573007840549', 'customer_name' => 'Pedro']);
    expect($proposal->draft->data['customer_name'])->toBe('Pedro')->and($proposal->draft->status)->toBe(WorkOrderDraft::PROPOSED);

    $other = $drafts->propose($this->actor, ['plate' => 'ABC123', 'customer_phone' => '123'])->draft;
    expect(fn () => $drafts->revise($other, 1, $this->actor, ['customer_phone' => '573007840549', 'mileage' => 5]))
        ->toThrow(\App\Services\Workshop\WorkOrderException::class, 'Solo se pueden completar los datos pedidos');
});

it('H-05: un nombre ya registrado tiene prioridad sobre el de la tarjeta: solo se asigna el teléfono', function () {
    $draft = app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'HSZ039', 'customer_name' => 'Pedro Pérez'])->draft;

    e1Share('Contacto Agenda', '+57 300 784 0549');
    $target = collect(e1Options(e1Sent()->last()))->first(fn ($id) => str_contains($id, ":d{$draft->id}:"));
    e1Press($target);

    $fresh = $draft->fresh();
    expect($target)->not->toBeNull()
        ->and($fresh->data['customer_phone'])->toBe('573007840549')
        ->and($fresh->data['customer_name'])->toBe('Pedro Pérez')
        ->and($fresh->version)->toBe(2)
        ->and(e1Sent()->map(fn ($m) => e1Body($m))->implode("\n"))->toContain('Cliente Pedro Pérez — 573007840549 asignado');
});

// ── H-07 ─────────────────────────────────────────────────────────────────

it('H-07: agregar trabajos sin orden abierta no guarda nada, devuelve los trabajos recibidos y ofrece una propuesta nueva; se abre solo con el botón', function () {
    $provider = e1Agent('agrégale a HSZ039 frenos 30 mil y alineación', [
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_CHANGES, ['plate' => 'HSZ039', 'changes' => [
            ['op' => 'add_item', 'description' => 'Frenos', 'cost' => 30000],
            ['op' => 'add_item', 'description' => 'Alineación'],
        ]]),
        ScriptedAIProvider::text('Recibí: Frenos $30.000 y Alineación. No hay una orden abierta de HSZ039. ¿Preparo una propuesta de orden nueva con esos trabajos?'),
    ]);

    $error = e1ToolResults($provider)[0]['error'];

    expect($error['code'])->toBe('no_open_order')
        ->and($error['message'])->toContain('pregúntale si quiere que prepare una propuesta de orden NUEVA')
        ->and($error['details']['new_order_offer'])->toBe(['plate' => 'HSZ039', 'services' => [
            ['description' => 'Frenos', 'cost' => 30000],
            ['description' => 'Alineación', 'cost' => null],
        ]])
        ->and(WorkOrderDraft::count())->toBe(0)
        ->and(WorkOrder::count())->toBe(0)
        ->and(e1Body(e1Sent()->last()))->toContain('¿Preparo una propuesta de orden nueva');

    // Acepta: la propuesta usa esos trabajos y la orden sigue sin abrirse hasta el botón.
    e1Agent('sí', [
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'plate' => 'HSZ039', 'services' => [['description' => 'Frenos', 'cost' => 30000], ['description' => 'Alineación']]]),
        ScriptedAIProvider::text('ok'),
    ]);
    $draft = WorkOrderDraft::sole();

    expect(WorkOrder::count())->toBe(0)->and(e1Body(e1Sent()->last()))->toContain('Total: $30.000');

    e1Press("wod:ok:{$draft->id}:{$draft->version}");
    expect(WorkOrder::sole()->items->pluck('description')->all())->toBe(['Frenos', 'Alineación']);
});

it('H-07: con la orden indicada ya finalizada también ofrece la propuesta nueva con su placa; sin trabajos para agregar no hay oferta', function () {
    $order = app(WorkOrderService::class)->register($this->actor, ['plate' => 'HSZ039', 'services' => [['description' => 'Aceite']]])->order;
    app(WorkOrderService::class)->finalize($order, $this->actor, $order->revision);

    $provider = e1Agent('a la orden ' . $order->id . ' agrégale frenos', [
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_CHANGES, ['order_id' => $order->id, 'changes' => [['op' => 'add_item', 'description' => 'Frenos']]]),
        ScriptedAIProvider::text('ok'),
    ]);
    $error = e1ToolResults($provider)[0]['error'];

    expect($error['code'])->toBe('order_finalized')
        ->and($error['details']['new_order_offer'])->toBe(['plate' => 'HSZ039', 'services' => [['description' => 'Frenos', 'cost' => null]]]);

    $provider = e1Agent('ponle 90 mil km a HSZ039', [
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_CHANGES, ['plate' => 'HSZ039', 'changes' => [['op' => 'set_mileage', 'mileage' => 90000]]]),
        ScriptedAIProvider::text('ok'),
    ]);

    expect(e1ToolResults($provider)[0]['error'])->toHaveKey('code', 'no_open_order')->not->toHaveKey('details')
        ->and(WorkOrderDraft::count())->toBe(0)
        ->and(WorkOrder::sole()->items->pluck('description')->all())->toBe(['Aceite']);
});
