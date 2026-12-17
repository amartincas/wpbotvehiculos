<?php

/*
 * Etapa 8 — captura con aprobación previa por WhatsApp.
 *
 * La IA solo propone; el backend arma la vista previa; la orden se crea
 * únicamente al pulsar «Aprobar» sobre la versión vigente. Un mensaje nuevo
 * nunca modifica un borrador: solo completar lo pedido o «Corregir» (id y
 * versión). Aprobar no autoriza ni envía el informe: la declaración del
 * taller es un botón posterior, nunca inferida por la IA.
 *
 * Todo es simulado: Meta (Graph API), Whisper y el proveedor de IA están
 * falseados con Http::fake / ScriptedAIProvider.
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WhatsAppMessage;
use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;
use App\Models\WorkOrderReportAuthorization;
use App\Models\WorkOrderReportDelivery;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\AI\Tools\WorkshopTools;
use App\Services\Workshop\ReportAuthorizationEvidence;
use App\Services\Workshop\ReportRequestResult;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderException;
use App\Services\Workshop\WorkOrderReportService;
use App\Services\Workshop\WorkOrderService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScriptedAIProvider;

const AP_MECHANIC = '573101111111';
const AP_MECHANIC_B = '573102222222';
const AP_CUSTOMER = '573001112233';
const AP_NEW_CUSTOMER = '573004445566';

beforeEach(function () {
    $this->metaOk = true;
    config(['ai.agent.primary.api_key' => 'sk-test', 'services.whatsapp.graph_version' => 'v20.0']);
    Http::fake([
        'graph.facebook.com/v20.0/media-*' => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=m']),
        'lookaside.fbsbx.com/*' => Http::response('OggS-audio', 200, ['Content-Type' => 'audio/ogg']),
        'api.openai.com/v1/audio/transcriptions' => fn () => Http::response(['text' => $this->transcript ?? '']),
        'graph.facebook.com/*' => fn (HttpRequest $r) => $this->metaOk && !in_array($r->data()['type'] ?? null, $this->failTypes ?? [], true)
            ? Http::response(['messages' => [['id' => 'wamid.out.' . uniqid('', true)]]])
            : Http::response(['error' => ['message' => 'Recipient not on WhatsApp', 'code' => 131026]], 400),
    ]);
    approvedReportTemplate();

    $this->storeA = Store::factory()->subscribed()->create(['name' => 'Taller A']);
    $this->storeB = Store::factory()->subscribed()->create(['name' => 'Taller B']);
    $this->mechanic = StoreManager::create(['store_id' => $this->storeA->id, 'phone' => AP_MECHANIC, 'name' => 'Mecánico A']);
    $this->mechanicB = StoreManager::create(['store_id' => $this->storeB->id, 'phone' => AP_MECHANIC_B, 'name' => 'Mecánico B']);
});

function apScript(\App\Services\AI\Providers\AIResponse ...$responses): ScriptedAIProvider
{
    $provider = new ScriptedAIProvider('openai', ...$responses);
    app()->instance(AIProviderInterface::class, $provider);

    return $provider;
}

function apMessage(string $phone, ?string $body, ?string $wamid = null, string $type = 'text', ?string $mediaId = null): void
{
    app()->call([new ProcessWhatsAppMessage($phone, $body, $wamid ?? 'wamid.' . uniqid('', true), $type, $mediaId), 'handle']);
}

function apPress(string $phone, string $replyId, ?string $wamid = null): void
{
    app()->call([new ProcessWhatsAppMessage($phone, null, $wamid ?? 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

/** Resultados de las tools de la última llamada al proveedor. */
function apToolResults(ScriptedAIProvider $provider): array
{
    return collect(end($provider->calls)['messages'])->where('role', 'tool')->map(fn ($m) => json_decode($m['content'], true))->values()->all();
}

/** Mensajes enviados a un teléfono (payloads de Graph). */
function apSent(string $phone): \Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === $phone)->map(fn ($p) => $p[0]->data())->values();
}

function apPreviews(string $phone): \Illuminate\Support\Collection
{
    return apSent($phone)->filter(fn ($m) => ($m['type'] ?? null) === 'interactive'
        && str_starts_with($m['interactive']['action']['buttons'][0]['reply']['id'] ?? '', 'wod:'))->values();
}

function apLastReply(string $phone): ?string
{
    return apSent($phone)->filter(fn ($m) => ($m['type'] ?? null) === 'text')->last()['text']['body'] ?? null;
}

function apPropose(array $args, string $reply = 'Revisa la vista previa.'): ScriptedAIProvider
{
    return apScript(ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, ...$args]), ScriptedAIProvider::text($reply));
}

function apUpdate(array $args, string $reply = 'Te envío la nueva vista previa.'): ScriptedAIProvider
{
    return apScript(ScriptedAIProvider::tool(WorkshopTools::UPDATE_DRAFT, $args), ScriptedAIProvider::text($reply));
}

function apButtons(array $preview): array
{
    return array_column(array_column($preview['interactive']['action']['buttons'], 'reply'), 'id');
}

describe('captura y aprobación por WhatsApp', function () {
    it('mensaje independiente: una propuesta, una vista previa con Aprobar/Corregir/Cancelar y, tras aprobar, exactamente una orden', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Cambio de aceite', 'cost' => 85000]]]);
        apMessage(AP_MECHANIC, 'ABC123 cambio de aceite 85 mil', 'wamid.m1');

        $draft = WorkOrderDraft::sole();
        expect(WorkOrder::count())->toBe(0)
            ->and($draft->status)->toBe(WorkOrderDraft::PROPOSED)
            ->and($draft->store_manager_id)->toBe($this->mechanic->id)
            ->and(apPreviews(AP_MECHANIC))->toHaveCount(1)
            ->and(apButtons(apPreviews(AP_MECHANIC)[0]))->toBe(["wod:ok:{$draft->id}:1", "wod:edit:{$draft->id}:1", "wod:no:{$draft->id}:1"]);

        apPress(AP_MECHANIC, "wod:ok:{$draft->id}:1");

        $order = WorkOrder::sole();
        expect($order->items->pluck('description')->all())->toBe(['Cambio de aceite'])
            ->and($order->report_status)->toBe(WorkOrder::REPORT_PENDING)
            ->and($draft->fresh()->only(['status', 'work_order_id']))->toBe(['status' => 'approved', 'work_order_id' => $order->id])
            ->and(apLastReply(AP_MECHANIC))->toContain("La Propuesta #{$draft->id} abrió la Orden #{$order->id}")->toContain('no tiene teléfono');
    });

    it('audio con varios trabajos del mismo vehículo: una sola orden con todos los trabajos', function () {
        $this->transcript = 'placa ABC123, le cambié el aceite por 85 mil, el filtro de aire por 30 mil y alineación, 90 mil kilómetros';
        $provider = apPropose([
            'plate' => 'ABC123', 'mileage' => 90000,
            'services' => [['description' => 'Cambio de aceite', 'cost' => 85000], ['description' => 'Filtro de aire', 'cost' => 30000], ['description' => 'Alineación']],
        ]);

        apMessage(AP_MECHANIC, null, 'wamid.audio1', 'audio', 'media-1');

        // La IA recibió la transcripción, no el audio.
        expect(collect($provider->calls[0]['messages'])->last()['content'])->toContain('[AUDIO]')->toContain('filtro de aire');

        $draft = WorkOrderDraft::sole();
        $body = apPreviews(AP_MECHANIC)[0]['interactive']['body']['text'];
        expect($body)->toContain('1. Cambio de aceite: $85.000')->toContain('2. Filtro de aire: $30.000')->toContain('3. Alineación')
            ->toContain('Total: $115.000')->toContain('Kilometraje: 90.000 km');

        apPress(AP_MECHANIC, "wod:ok:{$draft->id}:1");

        expect(WorkOrder::count())->toBe(1)
            ->and(WorkOrder::sole()->items)->toHaveCount(3);
    });

    it('audio sin datos obligatorios: pide solo lo que falta y lo completa sobre ESE borrador (id y versión)', function () {
        $this->transcript = 'le cambié el aceite al carro de don Pedro';
        $provider = apPropose(['services' => [['description' => 'Cambio de aceite']], 'customer_name' => 'Pedro'], '¿Cuál es la placa?');

        apMessage(AP_MECHANIC, null, 'wamid.audio2', 'audio', 'media-2');

        $draft = WorkOrderDraft::sole();
        expect(apToolResults($provider)[0]['data'])->toMatchArray(['status' => 'incomplete', 'missing' => ['placa']])
            ->and(apPreviews(AP_MECHANIC))->toHaveCount(0)
            ->and($draft->status)->toBe(WorkOrderDraft::COLLECTING)
            ->and(WorkOrder::count())->toBe(0);

        // El prompt informa a la IA cuál es la propuesta pendiente.
        $provider = apUpdate(['draft_id' => $draft->id, 'version' => 1, 'plate' => 'ABC123']);
        apMessage(AP_MECHANIC, 'ABC123');

        expect($provider->calls[0]['messages'][0]['content'])->toContain("draft_id={$draft->id}, version=1")
            ->and($draft->fresh()->only(['status', 'version']))->toBe(['status' => WorkOrderDraft::PROPOSED, 'version' => 2])
            ->and($draft->fresh()->data['services'])->toBe([['description' => 'Cambio de aceite', 'cost' => null]])
            ->and(apPreviews(AP_MECHANIC))->toHaveCount(1)
            ->and(WorkOrder::count())->toBe(0);
    });

    it('al completar datos faltantes no se pueden agregar trabajos a los ya capturados (no se fusionan mensajes)', function () {
        apPropose(['services' => [['description' => 'Cambio de aceite']]], '¿Placa?');
        apMessage(AP_MECHANIC, 'cambio de aceite');
        $draft = WorkOrderDraft::sole();

        $provider = apUpdate(['draft_id' => $draft->id, 'version' => 1, 'plate' => 'ABC123', 'services' => [['description' => 'Cambio de aceite'], ['description' => 'Frenos']]]);
        apMessage(AP_MECHANIC, 'ABC123, y también frenos');

        expect(apToolResults($provider)[0]['error']['code'])->toBe('not_requested')
            ->and($draft->fresh()->version)->toBe(1)
            ->and($draft->fresh()->data['services'])->toHaveCount(1);
    });

    it('botón Corregir: habilita la corrección de esa versión, genera una nueva versión y exige aprobarla', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Cambio de aceite', 'cost' => 80000]]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite 80 mil');
        $draft = WorkOrderDraft::sole();

        apPress(AP_MECHANIC, "wod:edit:{$draft->id}:1");
        expect($draft->fresh()->status)->toBe(WorkOrderDraft::CORRECTING)
            ->and(apLastReply(AP_MECHANIC))->toContain('Escribe qué quieres corregir')->toContain("Propuesta #{$draft->id} (versión 1");

        apUpdate(['draft_id' => $draft->id, 'version' => 1, 'services' => [['description' => 'Cambio de aceite', 'cost' => 85000]]]);
        apMessage(AP_MECHANIC, 'eran 85 mil');

        $draft->refresh();
        expect($draft->only(['status', 'version']))->toBe(['status' => WorkOrderDraft::PROPOSED, 'version' => 2])
            ->and(apPreviews(AP_MECHANIC))->toHaveCount(2)
            ->and(apPreviews(AP_MECHANIC)[1]['interactive']['body']['text'])->toContain('$85.000')->toContain('versión 2')
            ->and(apButtons(apPreviews(AP_MECHANIC)[1]))->toContain("wod:ok:{$draft->id}:2")
            ->and(WorkOrder::count())->toBe(0);

        apPress(AP_MECHANIC, "wod:ok:{$draft->id}:2");

        expect(WorkOrder::sole()->items->sole()->cost)->toBe('85000.00');
    });

    it('una versión anterior no se puede aprobar ni corregir: se rechaza y se reenvía la vigente', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        $draft = WorkOrderDraft::sole();
        apPress(AP_MECHANIC, "wod:edit:{$draft->id}:1");
        apUpdate(['draft_id' => $draft->id, 'version' => 1, 'mileage' => 50000]);
        apMessage(AP_MECHANIC, 'kilometraje 50 mil');

        apPress(AP_MECHANIC, "wod:ok:{$draft->id}:1");
        apPress(AP_MECHANIC, "wod:edit:{$draft->id}:1");

        // Una corrección que cita la versión vieja tampoco se aplica.
        $provider = apUpdate(['draft_id' => $draft->id, 'version' => 1, 'mileage' => 1]);
        apMessage(AP_MECHANIC, 'kilometraje 1');

        expect(WorkOrder::count())->toBe(0)
            ->and($draft->fresh()->only(['status', 'version']))->toBe(['status' => WorkOrderDraft::PROPOSED, 'version' => 2])
            ->and($draft->fresh()->data['mileage'])->toBe(50000)
            ->and(apToolResults($provider)[0]['error']['code'])->toBe('stale_version')
            ->and(apSent(AP_MECHANIC)->where('type', 'text')->pluck('text.body')->filter(fn ($b) => str_contains($b, 'ya no es la vigente')))->toHaveCount(2)
            // Cada rechazo reenvía la vista previa vigente (versión 2).
            ->and(apPreviews(AP_MECHANIC)->map(fn ($p) => apButtons($p)[0])->last())->toBe("wod:ok:{$draft->id}:2");
    });

    it('con varias propuestas pendientes (ninguna en foco), sin pulsar Corregir un mensaje no modifica ninguna aunque la IA lo intente', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        apPropose(['plate' => 'XYZ987', 'services' => [['description' => 'Frenos']]]);
        apMessage(AP_MECHANIC, 'XYZ987 frenos');
        [$draft, $other] = WorkOrderDraft::orderBy('id')->get()->all();

        $provider = apUpdate(['draft_id' => $draft->id, 'version' => 1, 'mileage' => 90000], 'Pulsa «Corregir» primero.');
        apMessage(AP_MECHANIC, 'ponle 90 mil km');

        expect(apToolResults($provider)[0]['error']['code'])->toBe('not_in_focus')
            ->and($draft->fresh()->only(['version', 'status']))->toBe(['version' => 1, 'status' => WorkOrderDraft::PROPOSED])
            ->and($draft->fresh()->data['mileage'])->toBeNull()
            ->and($other->fresh()->version)->toBe(1);
    });

    it('una corrección explícita modifica únicamente el borrador indicado', function () {
        $colleague = StoreManager::create(['store_id' => $this->storeA->id, 'phone' => '573103333333', 'name' => 'Compañero']);
        $other = app(WorkOrderDraftService::class)->propose(WorkOrderActor::whatsapp($colleague, 'wamid.c'), ['plate' => 'XYZ987', 'services' => [['description' => 'Frenos']]])->draft;

        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        $own = WorkOrderDraft::where('store_manager_id', $this->mechanic->id)->sole();
        apPress(AP_MECHANIC, "wod:edit:{$own->id}:1");

        // La IA apunta al borrador del compañero: se rechaza.
        $provider = apUpdate(['draft_id' => $other->id, 'version' => 1, 'mileage' => 1]);
        apMessage(AP_MECHANIC, 'kilometraje 1');
        expect(apToolResults($provider)[0]['error']['code'])->toBe('not_found');

        apUpdate(['draft_id' => $own->id, 'version' => 1, 'mileage' => 70000]);
        apMessage(AP_MECHANIC, 'kilometraje 70 mil');

        expect($own->fresh()->only(['version']) + ['mileage' => $own->fresh()->data['mileage']])->toBe(['version' => 2, 'mileage' => 70000])
            ->and($other->fresh()->version)->toBe(1)
            ->and($other->fresh()->data['mileage'])->toBeNull();
    });

    it('dos mensajes independientes con la misma placa nunca fusionan sus trabajos', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Cambio de aceite']]]);
        apMessage(AP_MECHANIC, 'ABC123 cambio de aceite');
        $first = WorkOrderDraft::sole();

        // Segundo mensaje con la misma placa mientras la primera sigue pendiente:
        // es otra propuesta, independiente; la primera no cambia.
        $provider = apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Frenos']]]);
        apMessage(AP_MECHANIC, 'ABC123 frenos');
        $second = WorkOrderDraft::latest('id')->first();

        expect(apToolResults($provider)[0]['data']['status'])->toBe('preview_queued')
            ->and(WorkOrderDraft::count())->toBe(2)
            ->and($second->id)->not->toBe($first->id)
            ->and($first->fresh()->only(['status', 'version']))->toBe(['status' => WorkOrderDraft::PROPOSED, 'version' => 1])
            ->and($first->fresh()->data['services'])->toBe([['description' => 'Cambio de aceite', 'cost' => null]]);

        apPress(AP_MECHANIC, "wod:ok:{$first->id}:1");

        // Con la primera ya abierta, «Abrir orden» sobre la segunda no abre: se
        // avisa y se reenvía la vista previa con «Abrir otra» (confirmación explícita).
        apPress(AP_MECHANIC, "wod:ok:{$second->id}:1");
        expect(WorkOrder::count())->toBe(1)
            ->and(apButtons(apPreviews(AP_MECHANIC)->last()))->toBe(["wod:another:{$second->id}:1", "wod:edit:{$second->id}:1", "wod:no:{$second->id}:1"])
            ->and(apPreviews(AP_MECHANIC)->last()['interactive']['body']['text'])->toContain('Ya hay orden abierta de ABC123');

        apPress(AP_MECHANIC, "wod:another:{$second->id}:1");

        expect(WorkOrder::orderBy('id')->get()->map(fn ($o) => $o->items->pluck('description')->all())->all())
            ->toBe([['Cambio de aceite'], ['Frenos']])
            ->and(WorkOrder::pluck('status')->unique()->all())->toBe([WorkOrder::STATUS_OPEN]);
    });

    it('un borrador pendiente no bloquea una nueva orden de otra placa ni se cancela', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');

        $provider = apPropose(['plate' => 'XYZ987', 'services' => [['description' => 'Frenos']]]);
        apMessage(AP_MECHANIC, 'XYZ987 frenos');

        expect(apToolResults($provider)[0]['data']['status'])->toBe('preview_queued')
            ->and(WorkOrderDraft::orderBy('id')->get()->map(fn ($d) => [$d->data['plate'], $d->status])->all())
            ->toBe([['ABC123', WorkOrderDraft::PROPOSED], ['XYZ987', WorkOrderDraft::PROPOSED]])
            ->and(apPreviews(AP_MECHANIC))->toHaveCount(2)
            ->and(WorkOrder::count())->toBe(0);
    });

    it('rechazo: cancelar la propuesta no crea ninguna orden y la propuesta ya no se puede aprobar', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Frenos']]]);
        apMessage(AP_MECHANIC, 'ABC123 frenos');
        $draft = WorkOrderDraft::sole();

        apPress(AP_MECHANIC, "wod:no:{$draft->id}:1");
        apPress(AP_MECHANIC, "wod:ok:{$draft->id}:1");

        expect(WorkOrder::count())->toBe(0)
            ->and($draft->fresh()->status)->toBe(WorkOrderDraft::REJECTED)
            ->and(apLastReply(AP_MECHANIC))->toContain("La propuesta #{$draft->id} fue cancelada y no abrió ninguna orden");
    });

    it('reprocesar el mismo mensaje (mismo WAMID) no crea versiones ni reenvía la vista previa; aprobar dos veces no duplica', function () {
        $args = ['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]];
        apPropose($args);
        apMessage(AP_MECHANIC, 'ABC123 aceite', 'wamid.same');
        apPropose($args);
        apMessage(AP_MECHANIC, 'ABC123 aceite', 'wamid.same');

        $draft = WorkOrderDraft::sole();
        expect($draft->version)->toBe(1)->and(apPreviews(AP_MECHANIC))->toHaveCount(1);

        apPress(AP_MECHANIC, "wod:ok:{$draft->id}:1", 'wamid.ok1');
        apPress(AP_MECHANIC, "wod:ok:{$draft->id}:1", 'wamid.ok2');

        expect(WorkOrder::count())->toBe(1)
            ->and(apLastReply(AP_MECHANIC))->toContain('ya se usó para abrir la Orden #' . WorkOrder::sole()->id)->toContain('No se creó otra orden');
    });

    it('aprobaciones simultáneas de la misma propuesta crean una sola orden (referencia única)', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        $draft = WorkOrderDraft::sole();
        $actor = WorkOrderActor::whatsapp($this->mechanic, 'wamid.x');

        // Simula la carrera: la orden ya se creó con la referencia del borrador
        // pero el borrador todavía figura como propuesto.
        $first = app(WorkOrderService::class)->register($actor->withReference("draft:{$draft->id}"), $draft->data);
        $decision = app(WorkOrderDraftService::class)->approve($draft, 1, $actor);

        expect($decision->order->id)->toBe($first->order->id)
            ->and(WorkOrder::count())->toBe(1);
    });

    it('una captura con dos vehículos no produce ninguna propuesta: se pide separarlos', function () {
        $provider = apPropose(['vehicle_count' => 2, 'plate' => 'ABC123', 'services' => [['description' => 'Aceite']]], 'Envíame cada vehículo por separado.');
        apMessage(AP_MECHANIC, 'ABC123 aceite y XYZ987 frenos');

        expect(apToolResults($provider)[0]['error']['code'])->toBe('multiple_vehicles')
            ->and(WorkOrderDraft::count())->toBe(0)
            ->and(apPreviews(AP_MECHANIC))->toHaveCount(0);
    });

    it('si la IA propone dos vehículos en el mismo mensaje, se anula la propuesta y no se envía vista previa ambigua', function () {
        $provider = apScript(
            ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]),
            ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'plate' => 'XYZ987', 'services' => [['description' => 'Frenos']]], 'call_2'),
            ScriptedAIProvider::text('Envíame cada vehículo por separado.'),
        );

        apMessage(AP_MECHANIC, 'ABC123 aceite y XYZ987 frenos');

        expect(apToolResults($provider)[1]['error']['code'])->toBe('multiple_vehicles')
            ->and(WorkOrderDraft::sole()->status)->toBe(WorkOrderDraft::REJECTED)
            ->and(apPreviews(AP_MECHANIC))->toHaveCount(0)
            ->and(WorkOrder::count())->toBe(0);
    });

    it('los trabajos de un mismo vehículo partidos en dos propuestas se anulan y se reproponen en una sola', function () {
        $provider = apScript(
            ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]),
            ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'plate' => 'ABC123', 'services' => [['description' => 'Frenos']]], 'call_2'),
            ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'plate' => 'ABC123', 'services' => [['description' => 'Aceite'], ['description' => 'Frenos']]], 'call_3'),
            ScriptedAIProvider::text('Revisa la vista previa.'),
        );

        apMessage(AP_MECHANIC, 'ABC123 aceite y frenos');

        $active = WorkOrderDraft::where('status', WorkOrderDraft::PROPOSED)->sole();
        expect(apToolResults($provider)[1]['error']['code'])->toBe('single_proposal')
            ->and($active->data['services'])->toHaveCount(2)
            ->and(apPreviews(AP_MECHANIC))->toHaveCount(1)
            ->and(apButtons(apPreviews(AP_MECHANIC)[0])[0])->toBe("wod:ok:{$active->id}:1");
    });

    it('la propuesta vence a las 24 h sin crear la orden', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        $draft = WorkOrderDraft::sole();

        $this->travel(WorkOrderDraft::TTL_HOURS + 1)->hours();
        apPress(AP_MECHANIC, "wod:ok:{$draft->id}:1");

        expect(WorkOrder::count())->toBe(0)->and(apLastReply(AP_MECHANIC))->toContain('venció');
    });
});

describe('aprobación separada de la autorización del informe', function () {
    it('aprobar una orden con teléfono solo la registra: sin declaración ni envío; la autorización se pide aparte', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']], 'customer_phone' => AP_CUSTOMER, 'customer_authorized_report' => true]);
        apMessage(AP_MECHANIC, 'ABC123 aceite, cliente 573001112233, sí autorizó el informe');
        $draft = WorkOrderDraft::sole();

        // El parámetro inventado no se guarda y la vista previa no ofrece "enviar".
        expect($draft->data)->not->toHaveKey('customer_authorized_report')
            ->and(apPreviews(AP_MECHANIC)[0]['interactive']['action']['buttons'])->toHaveCount(3)
            ->and(collect(apPreviews(AP_MECHANIC)[0]['interactive']['action']['buttons'])->pluck('reply.title')->all())->toBe(['Abrir orden', 'Corregir', 'Cancelar']);

        apPress(AP_MECHANIC, "wod:ok:{$draft->id}:1");

        $order = WorkOrder::sole();
        expect($order->report_authorization_id)->toBeNull()
            ->and($order->report_status)->toBe(WorkOrder::REPORT_PENDING)
            ->and(WorkOrderReportAuthorization::count())->toBe(0)
            ->and(WorkOrderReportDelivery::count())->toBe(0)
            ->and(apSent(AP_CUSTOMER))->toHaveCount(0)
            ->and(apSent(AP_MECHANIC)->where('type', 'text')->pluck('text.body')->last())->toContain('El informe solo se envía con la orden finalizada');

        // Después llegan, aparte, los botones de autorización.
        $prompt = apSent(AP_MECHANIC)->last();
        expect($prompt['type'])->toBe('interactive')
            ->and(apButtons($prompt))->toBe(["woa:yes:{$order->id}:" . AP_CUSTOMER, "woa:no:{$order->id}:" . AP_CUSTOMER]);
    });

    it('la autorización posterior del taller permite el envío (al finalizar) y queda registrada como declaración', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']], 'customer_phone' => AP_CUSTOMER]);
        apMessage(AP_MECHANIC, 'ABC123 aceite cliente 573001112233');
        apPress(AP_MECHANIC, 'wod:ok:' . WorkOrderDraft::sole()->id . ':1');
        $order = WorkOrder::sole();

        apPress(AP_MECHANIC, "woa:yes:{$order->id}:" . AP_CUSTOMER, 'wamid.press');

        // Orden abierta: la declaración queda registrada, pero no se envía nada.
        expect(WorkOrderReportDelivery::count())->toBe(0)
            ->and(apSent(AP_CUSTOMER))->toHaveCount(0)
            ->and(apLastReply(AP_MECHANIC))->toContain('Autorización registrada')->toContain('el informe solo se envía cuando la orden esté finalizada');

        // Finalizar (botón explícito) ofrece «Enviar informe»; enviarlo es otra pulsación.
        apPress(AP_MECHANIC, "wof:y:{$order->id}:{$order->revision}");
        $send = apSent(AP_MECHANIC)->last();
        expect($order->fresh()->status)->toBe(WorkOrder::STATUS_FINALIZED)
            ->and(apSent(AP_CUSTOMER))->toHaveCount(0)
            ->and($send['interactive']['action']['buttons'][0]['reply']['title'])->toBe('Enviar informe');

        apPress(AP_MECHANIC, $send['interactive']['action']['buttons'][0]['reply']['id']);

        $declaration = WorkOrderReportAuthorization::sole();
        expect($declaration->only(['work_order_id', 'store_id', 'customer_phone', 'declared_by_store_manager_id', 'channel', 'evidence_type', 'evidence_reference']))->toBe([
            'work_order_id' => $order->id,
            'store_id' => $this->storeA->id,
            'customer_phone' => AP_CUSTOMER,
            'declared_by_store_manager_id' => $this->mechanic->id,
            'channel' => 'whatsapp',
            'evidence_type' => 'whatsapp_button',
            'evidence_reference' => "wamid.press woa:yes:{$order->id}:" . AP_CUSTOMER,
        ])
            ->and($declaration->statement)->toContain('El taller declara')
            ->and(\App\Models\ContactConsent::count())->toBe(0)
            ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT)
            ->and(apSent(AP_CUSTOMER))->toHaveCount(1);
    });

    it('con la declaración, el envío sigue exigiendo las condiciones existentes (plantilla o ventana de 24 h)', function () {
        \App\Models\WhatsAppTemplate::query()->update(['meta_status' => 'pending']);
        $order = finalizeOrder(app(WorkOrderService::class)->register(WorkOrderActor::whatsapp($this->mechanic), ['plate' => 'ABC123', 'services' => [['description' => 'x']], 'customer_phone' => AP_CUSTOMER])->order);

        apPress(AP_MECHANIC, "woa:yes:{$order->id}:" . AP_CUSTOMER);

        expect(WorkOrderReportAuthorization::count())->toBe(1)
            ->and(WorkOrderReportDelivery::count())->toBe(0)
            ->and(apSent(AP_CUSTOMER))->toHaveCount(0)
            ->and(apLastReply(AP_MECHANIC))->toContain('plantilla');
    });

    it('«No enviar» en el botón de autorización no declara nada ni envía', function () {
        $order = app(WorkOrderService::class)->register(WorkOrderActor::whatsapp($this->mechanic), ['plate' => 'ABC123', 'services' => [['description' => 'x']], 'customer_phone' => AP_CUSTOMER])->order;

        apPress(AP_MECHANIC, "woa:no:{$order->id}:" . AP_CUSTOMER);

        expect(WorkOrderReportAuthorization::count())->toBe(0)
            ->and(WorkOrderReportDelivery::count())->toBe(0)
            ->and(apLastReply(AP_MECHANIC))->toContain('no se enviará');
    });

    it('si el cliente revocó directamente las comunicaciones operativas, la declaración del taller no basta', function () {
        app(\App\Services\Identity\ConsentService::class)->revoke(AP_CUSTOMER, \App\Models\ContactConsent::PURPOSE_WORK_NOTIFICATIONS, \App\Models\ContactConsent::SOURCE_WHATSAPP, 'wamid.stop');
        $order = app(WorkOrderService::class)->register(WorkOrderActor::whatsapp($this->mechanic), ['plate' => 'ABC123', 'services' => [['description' => 'x']], 'customer_phone' => AP_CUSTOMER])->order;

        apPress(AP_MECHANIC, "woa:yes:{$order->id}:" . AP_CUSTOMER);

        expect(WorkOrderReportDelivery::count())->toBe(0)
            ->and(apSent(AP_CUSTOMER))->toHaveCount(0)
            ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_PENDING)
            ->and(apLastReply(AP_MECHANIC))->toContain('pidió directamente no recibir');
    });
});

describe('correcciones y cambio de teléfono', function () {
    beforeEach(function () {
        $this->actor = WorkOrderActor::whatsapp($this->mechanic);
        $this->orders = app(WorkOrderService::class);
        $this->reports = app(WorkOrderReportService::class);
        $this->order = finalizeOrder($this->orders->register($this->actor, [
            'plate' => 'ABC123', 'services' => [['description' => 'Aceite', 'cost' => 80000]], 'mileage' => 85000, 'customer_phone' => AP_CUSTOMER,
        ], ReportAuthorizationEvidence::whatsappButton('wamid.b', 'x'))->order);
        $this->reports->request($this->order, $this->actor);
    });

    it('corregir placa, fecha, trabajos y kilometraje deja revisión con antes y después, sin borrar ni reenviar', function () {
        // Orden finalizada: la corrección es exclusiva del superadministrador (I4).
        $panelUser = \App\Models\User::factory()->create(['store_id' => $this->storeA->id, 'is_super_admin' => true]);
        $sentBefore = apSent(AP_CUSTOMER)->count();

        $order = $this->orders->correct($this->order, WorkOrderActor::panel($this->storeA, $panelUser), [
            'plate' => 'ABC124',
            'service_date' => storeToday($this->storeA)->subDay()->toDateString(),
            'services' => [['description' => 'Aceite', 'cost' => 85000], ['description' => 'Filtro']],
            'mileage' => 86000,
        ]);

        $revision = $order->revisions()->where('channel', 'panel')->sole();
        expect($order->vehicle->plate)->toBe('ABC124')
            ->and($order->revision)->toBe(2)
            ->and($order->items->pluck('description')->all())->toBe(['Aceite', 'Filtro'])
            ->and(array_keys($revision->changes))->toBe(['plate', 'service_date', 'services', 'mileage'])
            ->and($revision->changes['plate'])->toBe(['from' => 'ABC123', 'to' => 'ABC124'])
            ->and($revision->changes['mileage'])->toBe(['from' => 85000, 'to' => 86000])
            ->and($revision->changed_by_user_id)->toBe($panelUser->id)
            ->and($revision->channel)->toBe('panel')
            // El vehículo anterior sigue existiendo; la orden no se duplicó.
            ->and(\App\Models\Vehicle::where('plate', 'ABC123')->exists())->toBeTrue()
            ->and(WorkOrder::count())->toBe(1)
            // Ningún informe nuevo por la corrección.
            ->and(apSent(AP_CUSTOMER)->count())->toBe($sentBefore)
            ->and(WorkOrderReportDelivery::count())->toBe(1);

        // El reenvío de la versión corregida solo ocurre si se pide explícitamente.
        $resend = $this->reports->request($order, $this->actor);
        expect($resend->ok())->toBeTrue()
            ->and(WorkOrderReportDelivery::orderBy('id')->pluck('order_revision')->all())->toBe([1, 2]);
    });

    it('una corrección sin cambios no crea revisión', function () {
        $admin = WorkOrderActor::panel($this->storeA, \App\Models\User::factory()->create(['is_super_admin' => true]));
        $order = $this->orders->correct($this->order, $admin, ['mileage' => 85000]);

        // Solo la revisión de la finalización.
        expect($order->revision)->toBe(1)->and($order->revisions()->count())->toBe(1);
    });

    it('cambiar el teléfono anula la declaración: el nuevo número exige declararla de nuevo', function () {
        $order = $this->orders->updateCustomer($this->order, $this->actor, ['customer_phone' => AP_NEW_CUSTOMER]);

        expect($order->report_authorization_id)->toBeNull()
            ->and($this->reports->request($order, $this->actor)->code)->toBe(ReportRequestResult::NOT_AUTHORIZED)
            // La declaración anterior se conserva como evidencia histórica.
            ->and(WorkOrderReportAuthorization::sole()->customer_phone)->toBe(AP_CUSTOMER);

        // Un botón de autorización emitido para el número anterior ya no vale.
        apPress(AP_MECHANIC, "woa:yes:{$order->id}:" . AP_CUSTOMER);
        expect(WorkOrderReportAuthorization::count())->toBe(1)
            ->and(apLastReply(AP_MECHANIC))->toContain('cambió');

        apPress(AP_MECHANIC, "woa:yes:{$order->id}:" . AP_NEW_CUSTOMER);

        expect(WorkOrderReportAuthorization::count())->toBe(2)
            ->and(WorkOrderReportDelivery::latest('id')->first()->only(['recipient_phone', 'status']))->toBe(['recipient_phone' => AP_NEW_CUSTOMER, 'status' => 'sent']);
    });

    it('pulsar dos veces «Autorizó el envío» no duplica la declaración ni el envío', function () {
        $order = $this->orders->updateCustomer($this->order, $this->actor, ['customer_phone' => AP_NEW_CUSTOMER]);

        apPress(AP_MECHANIC, "woa:yes:{$order->id}:" . AP_NEW_CUSTOMER);
        apPress(AP_MECHANIC, "woa:yes:{$order->id}:" . AP_NEW_CUSTOMER);

        expect(WorkOrderReportAuthorization::where('customer_phone', AP_NEW_CUSTOMER)->count())->toBe(1)
            ->and(WorkOrderReportDelivery::where('recipient_phone', AP_NEW_CUSTOMER)->count())->toBe(1);
    });
});

describe('envío del informe', function () {
    beforeEach(function () {
        $this->actor = WorkOrderActor::whatsapp($this->mechanic);
        $this->reports = app(WorkOrderReportService::class);
    });

    it('sin teléfono queda pendiente; al agregarlo y declararlo se puede enviar, sin duplicar la orden', function () {
        $orders = app(WorkOrderService::class);
        $order = finalizeOrder($orders->register($this->actor, ['plate' => 'ABC123', 'services' => [['description' => 'x']]])->order);

        expect($this->reports->request($order, $this->actor)->code)->toBe(ReportRequestResult::MISSING_PHONE)
            ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_PENDING);

        $order = $orders->updateCustomer($order, $this->actor, ['customer_phone' => AP_CUSTOMER], ReportAuthorizationEvidence::panelAction('t'));

        expect($this->reports->request($order, $this->actor)->ok())->toBeTrue()
            ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT)
            ->and(WorkOrder::count())->toBe(1);
    });

    it('un envío exitoso no se repite; uno fallido se reintenta; uno en cola bloquea solicitudes simultáneas', function () {
        $order = finalizeOrder(app(WorkOrderService::class)->register($this->actor, ['plate' => 'ABC123', 'services' => [['description' => 'x']], 'customer_phone' => AP_CUSTOMER], ReportAuthorizationEvidence::panelAction('t'))->order);

        $this->metaOk = false;
        expect($this->reports->request($order, $this->actor)->ok())->toBeTrue();
        expect($order->fresh()->report_status)->toBe(WorkOrder::REPORT_FAILED);

        $this->metaOk = true;
        expect($this->reports->request($order, $this->actor)->ok())->toBeTrue()
            ->and($this->reports->request($order, $this->actor)->code)->toBe(ReportRequestResult::ALREADY_SENT)
            ->and(WorkOrderReportDelivery::orderBy('id')->pluck('status')->all())->toBe(['failed', 'sent']);

        // Un intento aún en cola (worker sin procesar): otra solicitud no crea otro.
        WorkOrderReportDelivery::query()->update(['status' => WorkOrderReportDelivery::QUEUED]);
        expect($this->reports->request($order, $this->actor)->code)->toBe(ReportRequestResult::IN_PROGRESS)
            ->and(WorkOrderReportDelivery::count())->toBe(2);
    });

    it('el estado del informe es independiente de la orden: un fallo de envío no altera la orden registrada', function () {
        $this->metaOk = false;
        $order = finalizeOrder(app(WorkOrderService::class)->register($this->actor, ['plate' => 'ABC123', 'services' => [['description' => 'x']], 'customer_phone' => AP_CUSTOMER], ReportAuthorizationEvidence::panelAction('t'))->order);
        $this->reports->request($order, $this->actor);

        $order->refresh();
        expect($order->report_status)->toBe(WorkOrder::REPORT_FAILED)
            ->and($order->items)->toHaveCount(1)
            ->and($order->revision)->toBe(1);
    });

    it('un estado de Meta que llega antes de cerrar el intento se aplica sin retroceder', function () {
        $order = finalizeOrder(app(WorkOrderService::class)->register($this->actor, ['plate' => 'ABC123', 'services' => [['description' => 'x']], 'customer_phone' => AP_CUSTOMER], ReportAuthorizationEvidence::panelAction('t'))->order);
        // El webhook "delivered" llega mientras el job aún no guardó el wamid en el intento.
        WhatsAppMessage::created(fn (WhatsAppMessage $m) => $m->customer_phone === AP_CUSTOMER
            ? WhatsAppMessage::whereKey($m->id)->update(['delivery_status' => 'delivered'])
            : null);

        $this->reports->request($order, $this->actor);

        expect(WorkOrderReportDelivery::sole()->status)->toBe(WorkOrderReportDelivery::DELIVERED);
    });
});

describe('aislamiento entre talleres', function () {
    it('un mecánico de otro taller no puede aprobar, cancelar ni autorizar con ids ajenos', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']], 'customer_phone' => AP_CUSTOMER]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        $draft = WorkOrderDraft::sole();
        $order = finalizeOrder(app(WorkOrderService::class)->register(WorkOrderActor::whatsapp($this->mechanic), ['plate' => 'XYZ987', 'services' => [['description' => 'x']], 'customer_phone' => AP_CUSTOMER])->order);

        apPress(AP_MECHANIC_B, "wod:ok:{$draft->id}:1");
        apPress(AP_MECHANIC_B, "wod:edit:{$draft->id}:1");
        apPress(AP_MECHANIC_B, "wod:no:{$draft->id}:1");
        apPress(AP_MECHANIC_B, "woa:yes:{$order->id}:" . AP_CUSTOMER);

        expect($draft->fresh()->status)->toBe(WorkOrderDraft::PROPOSED)
            ->and(WorkOrder::count())->toBe(1)
            ->and(WorkOrderReportAuthorization::count())->toBe(0)
            ->and(WorkOrderReportDelivery::count())->toBe(0)
            ->and(apLastReply(AP_MECHANIC_B))->toBe('Esa opción ya no está disponible para tu número.');
    });

    it('otro mecánico del MISMO taller tampoco aprueba la propuesta de su compañero por WhatsApp', function () {
        $colleague = StoreManager::create(['store_id' => $this->storeA->id, 'phone' => '573103333333', 'name' => 'Compañero']);
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        $draft = WorkOrderDraft::sole();

        apPress($colleague->phone, "wod:ok:{$draft->id}:1");

        expect(WorkOrder::count())->toBe(0)->and($draft->fresh()->status)->toBe(WorkOrderDraft::PROPOSED);
    });

    it('backend: un usuario del panel (aunque sea del mismo taller) no puede aprobar, corregir ni cancelar una propuesta de WhatsApp', function () {
        $draft = app(WorkOrderDraftService::class)->propose(WorkOrderActor::whatsapp($this->mechanic, 'wamid.p'), ['plate' => 'ABC123', 'services' => [['description' => 'x']]])->draft;
        $panel = WorkOrderActor::panel($this->storeA, \App\Models\User::factory()->create(['store_id' => $this->storeA->id]));
        $service = app(WorkOrderDraftService::class);

        foreach ([
            fn () => $service->approve($draft, 1, $panel),
            fn () => $service->revise($draft, 1, $panel, ['mileage' => 1]),
            fn () => $service->startCorrection($draft, 1, $panel),
            fn () => $service->reject($draft, 1, $panel),
        ] as $attempt) {
            expect($attempt)->toThrow(WorkOrderException::class, 'Propuesta no encontrada.');
        }

        expect($draft->fresh()->only(['status', 'version']))->toBe(['status' => WorkOrderDraft::PROPOSED, 'version' => 1])
            ->and(WorkOrder::count())->toBe(0);
    });

    it('un taller no puede corregir órdenes de otro ni ver sus propuestas en el panel', function () {
        $order = finalizeOrder(app(WorkOrderService::class)->register(WorkOrderActor::whatsapp($this->mechanic), ['plate' => 'ABC123', 'services' => [['description' => 'x']]])->order);

        expect(fn () => app(WorkOrderService::class)->correct($order, WorkOrderActor::whatsapp($this->mechanicB), ['mileage' => 1]))
            ->toThrow(WorkOrderException::class);

        $draft = app(WorkOrderDraftService::class)->propose(WorkOrderActor::whatsapp($this->mechanic), ['plate' => 'XYZ987', 'services' => [['description' => 'x']]])->draft;
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        $this->actingAs(\App\Models\User::factory()->create(['store_id' => $this->storeB->id]));

        // Panel solo interno: un usuario de taller no entra (403).
        $this->get(\App\Filament\Resources\WorkOrderResource::getUrl('review', ['draft' => $draft]))->assertForbidden();
        expect($order->fresh()->revision)->toBe(1);
    });
});

describe('completar datos faltantes (collecting)', function () {
    beforeEach(function () {
        // Propuesta a la que le falta la placa.
        apPropose(['services' => [['description' => 'Cambio de aceite', 'cost' => 80000]]], '¿Cuál es la placa?');
        apMessage(AP_MECHANIC, 'cambio de aceite 80 mil');
        $this->draft = WorkOrderDraft::sole();
    });

    it('la IA recibe explícitamente qué falta y la placa pedida se completa', function () {
        $provider = apUpdate(['draft_id' => $this->draft->id, 'version' => 1, 'plate' => 'abc 123']);
        apMessage(AP_MECHANIC, 'ABC123');

        expect($provider->calls[0]['messages'][0]['content'])->toContain('Falta: placa')
            ->and($this->draft->fresh()->only(['status', 'version']))->toBe(['status' => WorkOrderDraft::PROPOSED, 'version' => 2])
            ->and($this->draft->fresh()->data['plate'])->toBe('ABC123')
            ->and(apPreviews(AP_MECHANIC))->toHaveCount(1);
    });

    it('una orden nueva no puede introducir trabajos ni datos de otro cliente en el borrador anterior', function (array $changes) {
        $provider = apUpdate(['draft_id' => $this->draft->id, 'version' => 1, ...$changes]);
        apMessage(AP_MECHANIC, 'XYZ987 frenos, cliente Juan 573004445566');

        expect(apToolResults($provider)[0]['error']['code'])->toBe('not_requested')
            ->and($this->draft->fresh()->only(['version', 'status']))->toBe(['version' => 1, 'status' => WorkOrderDraft::COLLECTING])
            ->and($this->draft->fresh()->data['services'])->toEqual([['description' => 'Cambio de aceite', 'cost' => 80000]])
            ->and($this->draft->fresh()->data['customer_phone'])->toBeNull()
            ->and(apPreviews(AP_MECHANIC))->toHaveCount(0);
    })->with([
        'trabajos nuevos' => [['plate' => 'XYZ987', 'services' => [['description' => 'Frenos']]]],
        'trabajos modificados' => [['plate' => 'XYZ987', 'services' => [['description' => 'Frenos', 'cost' => 80000]]]],
        'cliente de otra orden' => [['plate' => 'XYZ987', 'customer_phone' => AP_NEW_CUSTOMER, 'customer_name' => 'Juan']],
    ]);

    it('repetir los trabajos ya capturados sin cambios no bloquea completar la placa', function () {
        $provider = apUpdate(['draft_id' => $this->draft->id, 'version' => 1, 'plate' => 'ABC123', 'services' => [['description' => 'Cambio de aceite', 'cost' => 80000]]]);
        apMessage(AP_MECHANIC, 'ABC123');

        expect(apToolResults($provider)[0]['ok'])->toBeTrue()
            ->and($this->draft->fresh()->data['plate'])->toBe('ABC123')
            ->and($this->draft->fresh()->data['services'])->toHaveCount(1);
    });

    it('los campos opcionales no pedidos no se completan', function () {
        $provider = apUpdate(['draft_id' => $this->draft->id, 'version' => 1, 'plate' => 'ABC123', 'mileage' => 90000]);
        apMessage(AP_MECHANIC, 'ABC123 con 90 mil km');

        expect(apToolResults($provider)[0]['error']['code'])->toBe('not_requested')
            ->and(apToolResults($provider)[0]['error']['message'])->toContain('kilometraje')
            ->and($this->draft->fresh()->data['plate'])->toBeNull()
            ->and($this->draft->fresh()->data['mileage'])->toBeNull();
    });

    it('un campo inválido se corrige sin modificar los demás datos', function () {
        $this->draft->forceFill(['status' => WorkOrderDraft::REJECTED])->save();
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite', 'cost' => 50000]], 'customer_phone' => '123', 'mileage' => 40000], 'El teléfono no es válido.');
        apMessage(AP_MECHANIC, 'ABC123 aceite 50 mil, 40 mil km, cliente 123');
        $draft = WorkOrderDraft::latest('id')->first();
        expect($draft->status)->toBe(WorkOrderDraft::COLLECTING);

        $provider = apUpdate(['draft_id' => $draft->id, 'version' => 1, 'customer_phone' => AP_CUSTOMER, 'mileage' => 1]);
        apMessage(AP_MECHANIC, 'el número es 573001112233');
        expect(apToolResults($provider)[0]['error']['code'])->toBe('not_requested');

        apUpdate(['draft_id' => $draft->id, 'version' => 1, 'customer_phone' => AP_CUSTOMER]);
        apMessage(AP_MECHANIC, 'el número es 573001112233');

        $draft->refresh();
        expect($draft->status)->toBe(WorkOrderDraft::PROPOSED)
            ->and($draft->data['customer_phone'])->toBe(AP_CUSTOMER)
            ->and($draft->data['plate'])->toBe('ABC123')
            ->and($draft->data['mileage'])->toBe(40000)
            ->and($draft->data['services'])->toEqual([['description' => 'Aceite', 'cost' => 50000]]);
    });
});

describe('recuperación de la propuesta pendiente (show_pending_draft)', function () {
    function apShow(array $args = []): ScriptedAIProvider
    {
        return apScript(ScriptedAIProvider::tool(WorkshopTools::SHOW_DRAFT, $args), ScriptedAIProvider::text('Revisa tu propuesta.'));
    }

    it('un borrador propuesto se reenvía con sus botones sin crear otra versión', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        $draft = WorkOrderDraft::sole();
        $before = $draft->only(['version', 'status', 'data_hash', 'updated_at']);

        $provider = apShow();
        apMessage(AP_MECHANIC, 'no me llegaron los botones');

        expect(apToolResults($provider)[0]['data'])->toMatchArray(['status' => 'preview_resent', 'draft_id' => $draft->id, 'version' => 1])
            ->and($draft->fresh()->only(['version', 'status', 'data_hash', 'updated_at']))->toEqual($before)
            ->and(WorkOrderDraft::count())->toBe(1)
            ->and(apPreviews(AP_MECHANIC))->toHaveCount(2)
            ->and(apButtons(apPreviews(AP_MECHANIC)[1]))->toBe(["wod:ok:{$draft->id}:1", "wod:edit:{$draft->id}:1", "wod:no:{$draft->id}:1"]);
    });

    it('un borrador en collecting muestra qué falta y permite cancelarlo', function () {
        apPropose(['services' => [['description' => 'Aceite']]], '¿Placa?');
        apMessage(AP_MECHANIC, 'aceite');
        $draft = WorkOrderDraft::sole();

        $provider = apShow();
        apMessage(AP_MECHANIC, 'muéstrame mi propuesta');

        $message = apSent(AP_MECHANIC)->firstWhere('type', 'interactive');
        expect(apToolResults($provider)[0]['data'])->toMatchArray(['status' => 'missing_data_shown', 'missing' => 'placa'])
            ->and($message['interactive']['body']['text'])->toContain('Falta: placa')
            ->and(apButtons($message))->toBe(["wod:no:{$draft->id}:1"])
            ->and($draft->fresh()->version)->toBe(1);

        apPress(AP_MECHANIC, "wod:no:{$draft->id}:1");

        expect($draft->fresh()->status)->toBe(WorkOrderDraft::REJECTED)
            ->and(WorkOrder::count())->toBe(0);
    });

    it('un mecánico no puede recuperar el borrador de otro', function () {
        $colleague = StoreManager::create(['store_id' => $this->storeA->id, 'phone' => '573103333333', 'name' => 'Compañero']);
        $other = app(WorkOrderDraftService::class)->propose(WorkOrderActor::whatsapp($colleague, 'wamid.c'), ['plate' => 'XYZ987', 'services' => [['description' => 'Frenos']]])->draft;

        $provider = apShow(['draft_id' => $other->id]);
        apMessage(AP_MECHANIC, "muéstrame la propuesta {$other->id}");
        expect(apToolResults($provider)[0]['error']['code'])->toBe('no_draft');

        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        $provider = apShow(['draft_id' => $other->id]);
        apMessage(AP_MECHANIC, "muéstrame la propuesta {$other->id}");

        expect(apToolResults($provider)[0]['error']['code'])->toBe('not_found')
            ->and(apPreviews(AP_MECHANIC)->flatMap(fn ($p) => apButtons($p))->filter(fn ($id) => str_contains($id, ":{$other->id}:")))->toBeEmpty()
            ->and(apSent($colleague->phone))->toHaveCount(0);
    });

    it('un fallo de envío no se presenta como exitoso, no crea versiones y se recupera después', function () {
        $this->failTypes = ['interactive'];
        $provider = apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]], 'Revisa la vista previa.');
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        $draft = WorkOrderDraft::sole();

        expect(apToolResults($provider)[0]['data']['status'])->toBe('preview_queued')
            ->and(apLastReply(AP_MECHANIC))->toContain('No pude enviarte la vista previa')
            ->and(WhatsAppMessage::where('content', 'like', '%¿Abrir esta orden?%')->value('delivery_status'))->toBe('failed');

        $provider = apShow();
        apMessage(AP_MECHANIC, 'ver propuesta');
        expect(apToolResults($provider)[0]['error']['code'])->toBe('delivery_failed');

        $this->failTypes = [];
        $provider = apShow();
        apMessage(AP_MECHANIC, 'ver propuesta');

        expect(apToolResults($provider)[0]['data']['status'])->toBe('preview_resent')
            ->and($draft->fresh()->version)->toBe(1)
            ->and(WorkOrderDraft::count())->toBe(1);

        apPress(AP_MECHANIC, "wod:ok:{$draft->id}:1");
        expect(WorkOrder::count())->toBe(1);
    });

    it('vista previa dividida: si falla la parte con los datos no se envían los botones; si fallan los botones se avisa', function () {
        $notes = str_repeat('Revisar holgura de la dirección. ', 40);

        $this->failTypes = ['text'];
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']], 'notes' => $notes]);
        apMessage(AP_MECHANIC, 'ABC123 aceite con notas largas');
        // Sin los datos no se ofrece aprobar.
        expect(apPreviews(AP_MECHANIC))->toHaveCount(0);

        $this->failTypes = ['interactive'];
        $provider = apShow();
        apMessage(AP_MECHANIC, 'ver propuesta');

        expect(apToolResults($provider)[0]['error']['code'])->toBe('delivery_failed')
            ->and(apSent(AP_MECHANIC)->where('type', 'text')->pluck('text.body')->filter(fn ($b) => str_contains($b, 'Vista previa')))->not->toBeEmpty();

        $this->failTypes = [];
        apShow();
        apMessage(AP_MECHANIC, 'ver propuesta');

        // Http::recorded incluye el intento fallido de botones; el último es el que llegó.
        expect(apPreviews(AP_MECHANIC)->last()['interactive']['body']['text'])->toStartWith('¿Abrir esta orden?')
            ->and(WorkOrderDraft::sole()->version)->toBe(1);
    });

    it('la recuperación no duplica órdenes ni altera la autorización del informe', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']], 'customer_phone' => AP_CUSTOMER]);
        apMessage(AP_MECHANIC, 'ABC123 aceite cliente 573001112233');
        $draft = WorkOrderDraft::sole();
        apPress(AP_MECHANIC, "wod:ok:{$draft->id}:1");
        $order = WorkOrder::sole();
        apPress(AP_MECHANIC, "woa:yes:{$order->id}:" . AP_CUSTOMER);

        $provider = apShow(['draft_id' => $draft->id]);
        apMessage(AP_MECHANIC, 'muéstrame la propuesta');

        expect(apToolResults($provider)[0]['error']['code'])->toBe('no_draft')
            ->and(WorkOrder::count())->toBe(1)
            ->and(WorkOrderReportAuthorization::count())->toBe(1)
            // Orden abierta: la declaración queda, el envío espera a la finalización.
            ->and(WorkOrderReportDelivery::count())->toBe(0)
            ->and($order->fresh()->report_authorization_id)->toBe(WorkOrderReportAuthorization::sole()->id)
            ->and($draft->fresh()->status)->toBe(WorkOrderDraft::APPROVED);
    });
});

describe('varias propuestas pendientes por mecánico', function () {
    function apDrafts(): \Illuminate\Support\Collection
    {
        return WorkOrderDraft::orderBy('id')->get();
    }

    it('caso real: con una propuesta pendiente de la misma placa, un audio de orden nueva crea otra propuesta y no exige cancelar la anterior', function () {
        apPropose(['plate' => 'CPP019', 'services' => [['description' => 'Cambio de aceite', 'cost' => 120000]]]);
        apMessage(AP_MECHANIC, 'CPP019 cambio de aceite 120 mil');
        $first = WorkOrderDraft::sole();

        $this->transcript = 'orden de trabajo para el vehículo de placas cpp 019, cambio de pastillas de freno delantera 180 mil pesos, '
            . 'rectificación de discos delanteros 70 mil pesos, revisión y limpieza del sistema de frenos 30 mil pesos';
        $provider = apPropose([
            'plate' => 'CPP 019',
            'services' => [
                ['description' => 'Cambio de pastillas de freno delanteras', 'cost' => 180000],
                ['description' => 'Rectificación de discos delanteros', 'cost' => 70000],
                ['description' => 'Revisión y limpieza del sistema de frenos', 'cost' => 30000],
            ],
        ]);
        apMessage(AP_MECHANIC, null, 'wamid.audio.cpp', 'audio', 'media-cpp');

        [$a, $b] = apDrafts()->all();
        expect(apToolResults($provider)[0]['data']['status'])->toBe('preview_queued')
            ->and(apDrafts())->toHaveCount(2)
            ->and([$a->data['plate'], $b->data['plate']])->toBe(['CPP019', 'CPP019'])
            ->and($a->only(['id', 'status', 'version']))->toBe(['id' => $first->id, 'status' => WorkOrderDraft::PROPOSED, 'version' => 1])
            ->and($a->data['services'])->toHaveCount(1)
            ->and($b->only(['status', 'version']))->toBe(['status' => WorkOrderDraft::PROPOSED, 'version' => 1])
            ->and($b->data['services'])->toHaveCount(3)
            // Cada una con su vista previa y sus propios botones.
            ->and(apPreviews(AP_MECHANIC))->toHaveCount(2)
            ->and(apButtons(apPreviews(AP_MECHANIC)[0]))->toBe(["wod:ok:{$a->id}:1", "wod:edit:{$a->id}:1", "wod:no:{$a->id}:1"])
            ->and(apButtons(apPreviews(AP_MECHANIC)[1]))->toBe(["wod:ok:{$b->id}:1", "wod:edit:{$b->id}:1", "wod:no:{$b->id}:1"]);

        // La IA ve ambas propuestas y la regla de que una orden nueva no exige cancelar.
        $prompt = $provider->calls[0]['messages'][0]['content'];
        expect($prompt)->toContain("draft_id={$a->id}")
            ->toContain('nunca pidas cancelar otra propuesta para registrar la nueva');
    });

    it('cada propuesta se aprueba por separado: dos órdenes independientes de la misma placa', function () {
        apPropose(['plate' => 'CPP019', 'services' => [['description' => 'Cambio de aceite']]]);
        apMessage(AP_MECHANIC, 'CPP019 aceite');
        apPropose(['plate' => 'CPP019', 'services' => [['description' => 'Pastillas de freno']]]);
        apMessage(AP_MECHANIC, 'CPP019 pastillas');
        [$a, $b] = apDrafts()->all();

        // Aprobar la segunda no toca la primera.
        apPress(AP_MECHANIC, "wod:ok:{$b->id}:1");
        expect($b->fresh()->status)->toBe(WorkOrderDraft::APPROVED)
            ->and($a->fresh()->only(['status', 'version']))->toBe(['status' => WorkOrderDraft::PROPOSED, 'version' => 1])
            ->and(WorkOrder::count())->toBe(1);

        // Ya hay una orden abierta de CPP019: abrir otra exige «Abrir otra».
        apPress(AP_MECHANIC, "wod:another:{$a->id}:1");
        apPress(AP_MECHANIC, "wod:another:{$a->id}:1"); // doble pulsación: idempotente

        $orders = WorkOrder::orderBy('id')->get();
        expect($orders)->toHaveCount(2)
            ->and($orders->map(fn ($o) => [$o->vehicle->plate, $o->items->pluck('description')->all()])->all())
            ->toBe([['CPP019', ['Pastillas de freno']], ['CPP019', ['Cambio de aceite']]])
            ->and($a->fresh()->work_order_id)->toBe($orders[1]->id)
            ->and($b->fresh()->work_order_id)->toBe($orders[0]->id);
    });

    it('una nueva solicitud para una placa con orden registrada nunca modifica esa orden', function () {
        apPropose(['plate' => 'CPP019', 'services' => [['description' => 'Cambio de aceite', 'cost' => 100000]]]);
        apMessage(AP_MECHANIC, 'CPP019 aceite');
        apPress(AP_MECHANIC, 'wod:ok:' . WorkOrderDraft::sole()->id . ':1');
        $order = WorkOrder::sole();
        $snapshot = [$order->revision, $order->items->pluck('description')->all(), $order->total()];

        apPropose(['plate' => 'CPP019', 'services' => [['description' => 'Pastillas de freno', 'cost' => 180000]]]);
        apMessage(AP_MECHANIC, 'CPP019 pastillas 180 mil');

        $order->refresh()->load('items');
        expect([$order->revision, $order->items->pluck('description')->all(), $order->total()])->toBe($snapshot)
            ->and(WorkOrder::count())->toBe(1)
            ->and(WorkOrderDraft::latest('id')->first()->status)->toBe(WorkOrderDraft::PROPOSED);
    });

    it('Cancelar y Corregir actúan solo sobre su propuesta; al corregir otra, la anterior vuelve a propuesta con sus botones vigentes', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Frenos']]]);
        apMessage(AP_MECHANIC, 'ABC123 frenos');
        apPropose(['plate' => 'XYZ987', 'services' => [['description' => 'Llantas']]]);
        apMessage(AP_MECHANIC, 'XYZ987 llantas');
        [$a, $b, $c] = apDrafts()->all();

        apPress(AP_MECHANIC, "wod:no:{$c->id}:1");
        apPress(AP_MECHANIC, "wod:edit:{$b->id}:1");
        expect(apDrafts()->pluck('status')->all())->toBe([WorkOrderDraft::PROPOSED, WorkOrderDraft::CORRECTING, WorkOrderDraft::REJECTED]);

        apPress(AP_MECHANIC, "wod:edit:{$a->id}:1");
        expect(apDrafts()->pluck('status')->all())->toBe([WorkOrderDraft::CORRECTING, WorkOrderDraft::PROPOSED, WorkOrderDraft::REJECTED])
            ->and(apDrafts()->pluck('version')->all())->toBe([1, 1, 1]);

        // Los botones de la que dejó de estar en corrección siguen valiendo.
        apPress(AP_MECHANIC, "wod:ok:{$b->id}:1");
        expect($b->fresh()->status)->toBe(WorkOrderDraft::APPROVED)
            ->and(WorkOrder::sole()->items->pluck('description')->all())->toBe(['Frenos'])
            ->and($a->fresh()->status)->toBe(WorkOrderDraft::CORRECTING);
    });

    it('un mensaje solo cambia la propuesta en foco: nunca otra de las pendientes', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite', 'cost' => 80000]]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Frenos', 'cost' => 50000]]]);
        apMessage(AP_MECHANIC, 'ABC123 frenos');
        [$a, $b] = apDrafts()->all();
        apPress(AP_MECHANIC, "wod:edit:{$a->id}:1");

        // La IA intenta cambiar la otra propuesta: se rechaza y no cambia nada.
        $provider = apUpdate(['draft_id' => $b->id, 'version' => 1, 'services' => [['description' => 'Frenos', 'cost' => 60000]]]);
        apMessage(AP_MECHANIC, 'eran 60 mil');
        expect(apToolResults($provider)[0]['error']['code'])->toBe('not_in_focus')
            ->and($b->fresh()->only(['status', 'version']))->toBe(['status' => WorkOrderDraft::PROPOSED, 'version' => 1]);

        // La propuesta en foco sí acepta la corrección.
        apUpdate(['draft_id' => $a->id, 'version' => 1, 'services' => [['description' => 'Aceite', 'cost' => 85000]]]);
        apMessage(AP_MECHANIC, 'el aceite eran 85 mil');
        expect($a->fresh()->only(['status', 'version']))->toBe(['status' => WorkOrderDraft::PROPOSED, 'version' => 2])
            ->and($b->fresh()->version)->toBe(1);
    });

    it('una propuesta incompleta anterior deja de estar en foco cuando llega otra orden: un mensaje no la completa', function () {
        apPropose(['services' => [['description' => 'Aceite']]]); // falta la placa (los trabajos ya no son obligatorios para abrir)
        apMessage(AP_MECHANIC, 'aceite');
        $incomplete = WorkOrderDraft::sole();
        expect($incomplete->status)->toBe(WorkOrderDraft::COLLECTING)
            ->and(app(WorkOrderDraftService::class)->focusFor(WorkOrderActor::whatsapp($this->mechanic))?->id)->toBe($incomplete->id);

        apPropose(['plate' => 'XYZ987', 'services' => [['description' => 'Frenos']]]);
        apMessage(AP_MECHANIC, 'XYZ987 frenos');

        $provider = apUpdate(['draft_id' => $incomplete->id, 'version' => 1, 'plate' => 'ABC123']);
        apMessage(AP_MECHANIC, 'ABC123');

        expect(apToolResults($provider)[0]['error']['code'])->toBe('not_in_focus')
            ->and($incomplete->fresh()->only(['status', 'version']))->toBe(['status' => WorkOrderDraft::COLLECTING, 'version' => 1])
            ->and(app(WorkOrderDraftService::class)->focusFor(WorkOrderActor::whatsapp($this->mechanic)))->toBeNull();
    });

    it('descartar con varias pendientes exige indicar cuál y solo descarta esa', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        apPropose(['plate' => 'XYZ987', 'services' => [['description' => 'Frenos']]]);
        apMessage(AP_MECHANIC, 'XYZ987 frenos');
        [$a, $b] = apDrafts()->all();

        $provider = apScript(ScriptedAIProvider::tool(WorkshopTools::DISCARD_DRAFT, []), ScriptedAIProvider::text('¿Cuál?'));
        apMessage(AP_MECHANIC, 'cancela la propuesta');
        expect(apToolResults($provider)[0]['error']['code'])->toBe('draft_required')
            ->and(array_column(apToolResults($provider)[0]['error']['details']['drafts'], 'draft_id'))->toBe([$b->id, $a->id])
            ->and(apDrafts()->pluck('status')->unique()->all())->toBe([WorkOrderDraft::PROPOSED]);

        apScript(ScriptedAIProvider::tool(WorkshopTools::DISCARD_DRAFT, ['draft_id' => $a->id]), ScriptedAIProvider::text('Listo.'));
        apMessage(AP_MECHANIC, 'cancela la de ABC123');
        expect(apDrafts()->pluck('status')->all())->toBe([WorkOrderDraft::REJECTED, WorkOrderDraft::PROPOSED]);
    });

    it('cada propuesta conserva su propio vencimiento', function () {
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]]);
        apMessage(AP_MECHANIC, 'ABC123 aceite');
        $this->travel(12)->hours();
        apPropose(['plate' => 'ABC123', 'services' => [['description' => 'Frenos']]]);
        apMessage(AP_MECHANIC, 'ABC123 frenos');
        [$a, $b] = apDrafts()->all();

        $this->travel(13)->hours();
        apPress(AP_MECHANIC, "wod:ok:{$a->id}:1");
        apPress(AP_MECHANIC, "wod:ok:{$b->id}:1");

        expect($a->fresh()->isActive())->toBeFalse()
            ->and($a->fresh()->work_order_id)->toBeNull()
            ->and($b->fresh()->status)->toBe(WorkOrderDraft::APPROVED)
            ->and(WorkOrder::sole()->items->pluck('description')->all())->toBe(['Frenos']);
    });

    it('reprocesar el mismo mensaje con otras propuestas pendientes no crea una propuesta duplicada', function () {
        apPropose(['plate' => 'XYZ987', 'services' => [['description' => 'Frenos']]]);
        apMessage(AP_MECHANIC, 'XYZ987 frenos');
        $args = ['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]];
        apPropose($args);
        apMessage(AP_MECHANIC, 'ABC123 aceite', 'wamid.repeat');
        $provider = apPropose($args);
        apMessage(AP_MECHANIC, 'ABC123 aceite', 'wamid.repeat');

        expect(apDrafts())->toHaveCount(2)
            ->and(apToolResults($provider)[0]['data']['status'])->toBe('already_proposed')
            ->and(apPreviews(AP_MECHANIC))->toHaveCount(2);
    });
});

describe('ciclo de vida tras registrar una propuesta', function () {
    function apPending(): array
    {
        return app(WorkOrderDraftService::class)->activeListFor(WorkOrderActor::whatsapp(test()->mechanic))->pluck('id')->all();
    }

    function apOrderSnapshot(WorkOrder $order): array
    {
        $order = $order->fresh()->load('items');

        return [$order->revision, $order->items->pluck('description')->all(), $order->total()];
    }

    it('al confirmar A queda registrada y deja de estar pendiente; B de la misma placa se crea al instante y da otra orden', function () {
        apPropose(['plate' => 'CPP019', 'services' => [['description' => 'Cambio de aceite', 'cost' => 100000]]]);
        apMessage(AP_MECHANIC, 'CPP019 aceite');
        $a = WorkOrderDraft::sole();
        apPress(AP_MECHANIC, "wod:ok:{$a->id}:1");

        $a->refresh();
        expect($a->status)->toBe(WorkOrderDraft::APPROVED)
            ->and($a->work_order_id)->toBe(WorkOrder::sole()->id)
            ->and($a->decided_at)->not->toBeNull()
            ->and($a->isActive())->toBeFalse()
            ->and(WorkOrderDraft::active()->count())->toBe(0)
            ->and(apPending())->toBe([]);

        $provider = apPropose(['plate' => 'CPP019', 'services' => [['description' => 'Pastillas de freno', 'cost' => 180000]]]);
        apMessage(AP_MECHANIC, 'CPP019 pastillas 180 mil');
        $b = WorkOrderDraft::latest('id')->first();

        expect(apToolResults($provider)[0]['data']['status'])->toBe('preview_queued')
            ->and($b->id)->not->toBe($a->id)
            ->and($b->status)->toBe(WorkOrderDraft::PROPOSED)
            ->and(apPending())->toBe([$b->id])
            ->and($provider->calls[0]['messages'][0]['content'])->not->toContain("draft_id={$a->id}");

        apPress(AP_MECHANIC, "wod:another:{$b->id}:1"); // ya hay una abierta de CPP019

        $orders = WorkOrder::orderBy('id')->get();
        expect($orders)->toHaveCount(2)
            ->and($orders->map(fn ($o) => [$o->vehicle->plate, $o->items->pluck('description')->all()])->all())
            ->toBe([['CPP019', ['Cambio de aceite']], ['CPP019', ['Pastillas de freno']]])
            ->and([$a->fresh()->work_order_id, $b->fresh()->work_order_id])->toBe([$orders[0]->id, $orders[1]->id])
            ->and(apPending())->toBe([]);
    });

    it('con una tercera propuesta pendiente, registrar A y B no la altera', function () {
        apPropose(['plate' => 'XYZ987', 'services' => [['description' => 'Llantas', 'cost' => 400000]]]);
        apMessage(AP_MECHANIC, 'XYZ987 llantas');
        $c = WorkOrderDraft::sole();
        $cBefore = $c->only(['status', 'version', 'data', 'expires_at']);

        apPropose(['plate' => 'CPP019', 'services' => [['description' => 'Cambio de aceite']]]);
        apMessage(AP_MECHANIC, 'CPP019 aceite');
        $a = WorkOrderDraft::latest('id')->first();
        apPress(AP_MECHANIC, "wod:ok:{$a->id}:1");
        expect(apPending())->toBe([$c->id]);

        apPropose(['plate' => 'CPP019', 'services' => [['description' => 'Pastillas de freno']]]);
        apMessage(AP_MECHANIC, 'CPP019 pastillas');
        $b = WorkOrderDraft::latest('id')->first();
        expect(apPending())->toBe([$b->id, $c->id]);
        apPress(AP_MECHANIC, "wod:another:{$b->id}:1"); // ya hay una abierta de CPP019

        expect(WorkOrder::count())->toBe(2)
            ->and($c->fresh()->only(['status', 'version', 'data', 'expires_at']))->toEqual($cBefore)
            ->and($c->fresh()->work_order_id)->toBeNull()
            ->and(apPending())->toBe([$c->id]);

        // C sigue decidiéndose con sus propios botones.
        apPress(AP_MECHANIC, "wod:ok:{$c->id}:1");
        expect(WorkOrder::count())->toBe(3)
            ->and(WorkOrder::latest('id')->first()->items->pluck('description')->all())->toBe(['Llantas']);
    });

    it('doble confirmación y reprocesamiento del mismo botón no duplican la orden', function () {
        apPropose(['plate' => 'CPP019', 'services' => [['description' => 'Cambio de aceite']]]);
        apMessage(AP_MECHANIC, 'CPP019 aceite');
        $a = WorkOrderDraft::sole();

        apPress(AP_MECHANIC, "wod:ok:{$a->id}:1", 'wamid.ok.1');
        apPress(AP_MECHANIC, "wod:ok:{$a->id}:1", 'wamid.ok.1'); // reprocesamiento del mismo mensaje
        apPress(AP_MECHANIC, "wod:ok:{$a->id}:1", 'wamid.ok.2'); // segunda pulsación
        $order = WorkOrder::sole();

        expect($a->fresh()->work_order_id)->toBe($order->id)
            ->and($order->items)->toHaveCount(1)
            ->and(apLastReply(AP_MECHANIC))->toContain("ya se usó para abrir la Orden #{$order->id}");
    });

    it('los botones antiguos de una propuesta registrada se rechazan sin alterar la orden', function () {
        apPropose(['plate' => 'CPP019', 'services' => [['description' => 'Cambio de aceite', 'cost' => 100000]]]);
        apMessage(AP_MECHANIC, 'CPP019 aceite');
        $a = WorkOrderDraft::sole();
        apPress(AP_MECHANIC, "wod:ok:{$a->id}:1");
        $order = WorkOrder::sole();
        $snapshot = apOrderSnapshot($order);

        apPress(AP_MECHANIC, "wod:edit:{$a->id}:1");
        expect(apLastReply(AP_MECHANIC))->toContain("La propuesta #{$a->id} ya se usó para abrir la Orden #{$order->id}");

        apPress(AP_MECHANIC, "wod:no:{$a->id}:1");
        expect(apLastReply(AP_MECHANIC))->toContain('ya se usó para abrir la Orden')->toContain('Cancelar ya no aplica');

        expect($a->fresh()->status)->toBe(WorkOrderDraft::APPROVED)
            ->and($a->fresh()->work_order_id)->toBe($order->id)
            ->and(WorkOrder::count())->toBe(1)
            ->and(apOrderSnapshot($order))->toBe($snapshot)
            ->and(apPending())->toBe([]);
    });
});
