<?php

/*
 * Flujo por WhatsApp: el personal del taller propone (IA + tools), aprueba
 * con botones (sin IA) y consulta órdenes; el backend valida y autoriza; el
 * propietario registrado consulta su historial; el no registrado no.
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WorkOrder;
use App\Models\WorkOrderReportDelivery;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\AI\Tools\OwnerTools;
use App\Services\AI\Tools\WorkshopTools;
use App\Services\Identity\IdentityService;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScriptedAIProvider;

const MECHANIC_A = '573101111111';
const OWNER = '573001112233';

beforeEach(function () {
    Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.out.' . uniqid('', true)]]])]);
    approvedReportTemplate();

    $this->storeA = Store::factory()->subscribed()->create(['name' => 'Taller A']);
    $this->storeB = Store::factory()->subscribed()->create(['name' => 'Taller B']);
    $this->mechanicA = StoreManager::create(['store_id' => $this->storeA->id, 'phone' => MECHANIC_A, 'name' => 'Mecánico A']);
    $this->mechanicB = StoreManager::create(['store_id' => $this->storeB->id, 'phone' => '573102222222', 'name' => 'Mecánico B']);
});

function script(\App\Services\AI\Providers\AIResponse ...$responses): ScriptedAIProvider
{
    $provider = new ScriptedAIProvider('openai', ...$responses);
    app()->instance(AIProviderInterface::class, $provider);

    return $provider;
}

function whatsappFrom(string $phone, string $body, ?string $wamid = null): void
{
    app()->call([new ProcessWhatsAppMessage($phone, $body, $wamid ?? 'wamid.' . uniqid('', true), 'text'), 'handle']);
}

function pressButton(string $phone, string $replyId, ?string $wamid = null): void
{
    app()->call([new ProcessWhatsAppMessage($phone, null, $wamid ?? 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

function lastToolResult(ScriptedAIProvider $provider): array
{
    $messages = end($provider->calls)['messages'];

    return json_decode(collect($messages)->last(fn ($m) => $m['role'] === 'tool')['content'], true);
}

function sentTextsTo(string $phone): array
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === $phone)->map(fn ($p) => $p[0]->data())->values()->all();
}

it('el mecánico propone por WhatsApp, aprueba, declara la autorización con el botón y el informe le llega al cliente no registrado, sin confirmaciones', function () {
    $provider = script(
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, [
            'vehicle_count' => 1, 'plate' => 'ABC123', 'mileage' => 85000,
            'services' => [['description' => 'Cambio de aceite', 'cost' => 85000]],
            'customer_phone' => OWNER, 'customer_name' => 'Ana',
        ]),
        ScriptedAIProvider::text('Revisa la vista previa y apruébala.'),
    );

    whatsappFrom(MECHANIC_A, 'ABC123 85000 km cambio de aceite 85 mil, cliente Ana 573001112233', 'wamid.reg.1');

    // La IA solo propuso: nada registrado todavía.
    expect(lastToolResult($provider)['data']['status'])->toBe('preview_queued')
        ->and(WorkOrder::count())->toBe(0);

    $draft = \App\Models\WorkOrderDraft::sole();
    $preview = collect(sentTextsTo(MECHANIC_A))->firstWhere('type', 'interactive');
    expect($preview['interactive']['body']['text'])->toContain('Vista previa')->toContain('ABC123')->toContain('Cambio de aceite: $85.000')
        ->and(array_column(array_column($preview['interactive']['action']['buttons'], 'reply'), 'id'))
        ->toBe(["wod:ok:{$draft->id}:1", "wod:edit:{$draft->id}:1", "wod:no:{$draft->id}:1"]);

    pressButton(MECHANIC_A, "wod:ok:{$draft->id}:1", 'wamid.btn.1');

    $order = WorkOrder::sole();
    expect($order->report_status)->toBe(WorkOrder::REPORT_PENDING)
        ->and(sentTextsTo(OWNER))->toHaveCount(0);

    pressButton(MECHANIC_A, "woa:yes:{$order->id}:" . OWNER, 'wamid.btn.2');

    // La orden sigue abierta: la declaración queda registrada, el informe no sale.
    expect($order->fresh()->report_status)->toBe(WorkOrder::REPORT_PENDING)
        ->and(sentTextsTo(OWNER))->toHaveCount(0);

    // Finalizar (botón) y luego «Enviar informe» (otro botón): finalizar no envía solo.
    pressButton(MECHANIC_A, "wof:y:{$order->id}:{$order->fresh()->revision}", 'wamid.btn.3');
    $send = collect(sentTextsTo(MECHANIC_A))->where('type', 'interactive')->last();
    expect($send['interactive']['action']['buttons'][0]['reply']['title'])->toBe('Enviar informe')
        ->and(sentTextsTo(OWNER))->toHaveCount(0);
    pressButton(MECHANIC_A, $send['interactive']['action']['buttons'][0]['reply']['id'], 'wamid.btn.4');

    $order->refresh();
    expect($order->store_id)->toBe($this->storeA->id)
        ->and($order->created_by_store_manager_id)->toBe($this->mechanicA->id)
        ->and($order->source_reference)->toBe("draft:{$draft->id}")
        ->and($order->status)->toBe(WorkOrder::STATUS_FINALIZED)
        ->and($order->finalized_by_store_manager_id)->toBe($this->mechanicA->id)
        ->and($order->report_status)->toBe(WorkOrder::REPORT_SENT)
        ->and($order->reportAuthorization->evidence_reference)->toBe("wamid.btn.2 woa:yes:{$order->id}:" . OWNER);

    // Al cliente le llega solo el informe (ningún mensaje pidiéndole confirmar).
    $toOwner = sentTextsTo(OWNER);
    expect($toOwner)->toHaveCount(1)->and($toOwner[0]['type'])->toBe('template');
});

it('el taller declarado por el sistema manda: la IA no puede proponer ni registrar en otro taller', function () {
    script(
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, [
            'vehicle_count' => 1, 'plate' => 'ABC123', 'services' => [['description' => 'x']], 'store_id' => $this->storeB->id,
        ]),
        ScriptedAIProvider::text('ok'),
    );

    whatsappFrom(MECHANIC_A, 'registra ABC123');
    $draft = \App\Models\WorkOrderDraft::sole();
    pressButton(MECHANIC_A, "wod:ok:{$draft->id}:1");

    expect($draft->store_id)->toBe($this->storeA->id)
        ->and(WorkOrder::sole()->store_id)->toBe($this->storeA->id);
});

it('si faltan datos obligatorios la tool lo indica, no envía vista previa y no guarda ninguna orden', function () {
    $provider = script(
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'services' => [['description' => 'Aceite']]]),
        ScriptedAIProvider::text('¿Cuál es la placa?'),
    );

    whatsappFrom(MECHANIC_A, 'cambio de aceite');

    // Para abrir solo es obligatoria la placa (los trabajos se exigen al finalizar).
    expect(lastToolResult($provider)['data'])->toMatchArray(['status' => 'incomplete', 'missing' => ['placa']])
        ->and(collect(sentTextsTo(MECHANIC_A))->where('type', 'interactive'))->toBeEmpty()
        ->and(WorkOrder::count())->toBe(0);
});

it('el taller consulta sus órdenes por WhatsApp y no ve las de otro taller (ni por id)', function () {
    $service = app(WorkOrderService::class);
    $own = $service->register(WorkOrderActor::whatsapp($this->mechanicA), ['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]])->order;
    $foreign = $service->register(WorkOrderActor::whatsapp($this->mechanicB), ['plate' => 'ABC123', 'services' => [['description' => 'Frenos de B']], 'customer_phone' => OWNER])->order;

    $provider = script(
        ScriptedAIProvider::tool(WorkshopTools::FIND_WORK_ORDERS, ['plate' => 'ABC123']),
        ScriptedAIProvider::tool(WorkshopTools::SEND_REPORT, ['order_id' => $foreign->id], 'call_2'),
        ScriptedAIProvider::tool(WorkshopTools::SET_CUSTOMER, ['order_id' => $foreign->id, 'customer_phone' => '573009999999'], 'call_3'),
        ScriptedAIProvider::text('Listo'),
    );

    whatsappFrom(MECHANIC_A, 'historial de ABC123');

    $toolMessages = collect(end($provider->calls)['messages'])->where('role', 'tool')->map(fn ($m) => json_decode($m['content'], true))->values();

    expect(array_column($toolMessages[0]['data']['orders'], 'order_id'))->toBe([$own->id])
        ->and($toolMessages[1]['error']['code'])->toBe('not_found')
        ->and($toolMessages[2]['error']['code'])->toBe('not_found')
        ->and($foreign->fresh()->customer_phone)->toBe(OWNER)
        ->and(WorkOrderReportDelivery::count())->toBe(0);
});

it('envío posterior por WhatsApp: agrega el teléfono a una orden finalizada, el mecánico declara la autorización con el botón y sale el informe', function () {
    $order = finalizeOrder(app(WorkOrderService::class)->register(WorkOrderActor::whatsapp($this->mechanicA), ['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]])->order);

    $provider = script(
        ScriptedAIProvider::tool(WorkshopTools::SET_CUSTOMER, ['order_id' => $order->id, 'customer_phone' => OWNER]),
        ScriptedAIProvider::tool(WorkshopTools::SEND_REPORT, ['order_id' => $order->id], 'call_2'),
        ScriptedAIProvider::text('Confirma la autorización con el botón.'),
    );

    whatsappFrom(MECHANIC_A, "el cliente de la orden {$order->id} es 573001112233 y autorizó");

    // Aunque el texto diga "autorizó", la IA no puede declararlo: se piden los botones.
    $tools = collect(end($provider->calls)['messages'])->where('role', 'tool')->map(fn ($m) => json_decode($m['content'], true))->values();
    expect($tools[0]['data']['report_authorized'])->toBeFalse()
        ->and($tools[1]['error']['code'])->toBe('not_authorized')
        ->and(WorkOrderReportDelivery::count())->toBe(0)
        ->and(collect(sentTextsTo(MECHANIC_A))->where('type', 'interactive')->pluck('interactive.action.buttons.0.reply.id')->unique()->values()->all())
        ->toBe(["woa:yes:{$order->id}:" . OWNER]);

    pressButton(MECHANIC_A, "woa:yes:{$order->id}:" . OWNER);

    expect(WorkOrder::count())->toBe(1)
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT)
        ->and(WorkOrderReportDelivery::sole()->recipient_phone)->toBe(OWNER);
});

describe('propietario', function () {
    beforeEach(function () {
        $service = app(WorkOrderService::class);
        $service->register(WorkOrderActor::whatsapp($this->mechanicA), ['plate' => 'ABC123', 'services' => [['description' => 'Aceite en A']], 'customer_phone' => OWNER]);
        $service->register(WorkOrderActor::whatsapp($this->mechanicB), ['plate' => 'ABC123', 'services' => [['description' => 'Frenos en B']], 'customer_phone' => OWNER]);
        // Otro cliente con el mismo vehículo: no es historial de OWNER.
        $service->register(WorkOrderActor::whatsapp($this->mechanicB), ['plate' => 'ABC123', 'services' => [['description' => 'Trabajo de otro cliente']], 'customer_phone' => '573004445566']);
        $service->register(WorkOrderActor::whatsapp($this->mechanicA), ['plate' => 'ZZZ999', 'services' => [['description' => 'Sin cliente']]]);
    });

    it('registrado: consulta el historial de las órdenes en que fue cliente, de todos los talleres, del vehículo que vinculó', function () {
        $owner = app(IdentityService::class)->registerOwner(OWNER);
        app(\App\Services\Owner\OwnerVehicleService::class)->link($owner, 'ABC123', 'wamid.test-link');
        $provider = script(
            ScriptedAIProvider::tool(OwnerTools::GET_MY_HISTORY, ['plate' => 'abc 123']),
            ScriptedAIProvider::tool(OwnerTools::LIST_MY_VEHICLES, [], 'call_2'),
            ScriptedAIProvider::text('Este es tu historial'),
        );

        whatsappFrom(OWNER, '¿qué le han hecho a mi carro?');

        $tools = collect(end($provider->calls)['messages'])->where('role', 'tool')->map(fn ($m) => json_decode($m['content'], true))->values();
        $orders = $tools[0]['data']['entries'];

        expect(\App\Models\Conversation::where('customer_phone', OWNER)->value('context_key'))->toBe('owner')
            ->and(collect($orders)->pluck('services.0.description')->sort()->values()->all())->toBe(['Aceite en A', 'Frenos en B'])
            ->and(collect($orders)->pluck('workshop')->sort()->values()->all())->toBe(['Taller A', 'Taller B'])
            // Órdenes aún abiertas: el estado va interpretado para no darlas por terminadas.
            ->and(collect($orders)->pluck('status_label')->unique()->values()->all())->toBe(['Abierta'])
            // Procedencia explícita: órdenes reportadas por talleres.
            ->and(collect($orders)->pluck('source')->unique()->values()->all())->toBe(['workshop'])
            ->and($provider->calls[0]['messages'][0]['content'])->toContain('una orden «Abierta» es una intervención en curso')
            ->and($tools[1]['data']['vehicles'])->toBe([['plate' => 'ABC123', 'vehicle' => '']])
            ->and($tools[1]['data']['suggested_plates'])->toBe([]);
    });

    it('no registrado: no tiene tools de historial ni acceso', function () {
        $provider = script(ScriptedAIProvider::text('Para consultar tu historial necesitas registrarte.'));

        whatsappFrom(OWNER, '¿qué le han hecho a mi carro?');

        // Solo las tools del registro de un taller (GuestTools); ninguna de historial.
        expect(array_column(array_column($provider->calls[0]['tools'], 'function'), 'name'))->toBe([\App\Services\AI\Tools\GuestTools::PROPOSE_REGISTRATION, \App\Services\AI\Tools\GuestTools::SHOW_REGISTRATION, \App\Services\AI\Tools\GuestTools::PROPOSE_OWNER_REGISTRATION])
            ->and($provider->calls[0]['messages'][0]['content'])->toContain('no está registrado');

        expect(fn () => app(\App\Services\Workshop\OwnerHistoryService::class)->ownerFor(OWNER))
            ->toThrow(\App\Services\Workshop\WorkOrderException::class);
    });
});
