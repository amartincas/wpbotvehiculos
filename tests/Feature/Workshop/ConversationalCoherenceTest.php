<?php

/*
 * E0 — coherencia entre respuestas, estados y acciones por WhatsApp.
 *
 * H-03 una acción que entrega su propio mensaje no produce además el texto
 *      de la IA (DeliversOwnReply); la vista previa trae el total.
 * H-09 botones de propuestas que ya no están vigentes: aprobada (con su
 *      orden), cancelada o vencida, con el siguiente paso.
 * H-10 autorizar con la orden abierta solo declara: ninguna entrega; se
 *      ofrece finalizar; al finalizar se ofrece el envío.
 * H-12 los textos nombran el botón real («Abrir orden» / «Abrir otra»,
 *      «Autorizó el envío»).
 * H-14 pedir asociar fotos ya recibidas indicando la placa usa las fotos
 *      pendientes (sin reenviarlas) y exige la confirmación con botón.
 * H-15 consultar las fotos de una orden: imágenes + un único mensaje final.
 *
 * Cierre E0: pregunta + acción en un mensaje (respuesta marcada
 * [RESPUESTA APARTE]); informe ya enviado / falta autorización con una sola
 * respuesta; «estas imágenes» = último envío del gestor (nunca de otro),
 * envíos ambiguos → elegir, placa ya identificada → no se sobrescribe.
 *
 * Meta y la IA están falseados (Http::fake / ScriptedAIProvider).
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WhatsAppMessage;
use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;
use App\Models\WorkOrderPhoto;
use App\Models\WorkOrderReportDelivery;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\AI\Tools\WorkshopTools;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ScriptedAIProvider;

const CO_MECHANIC = '573106666661';
const CO_MECHANIC_2 = '573106666662';
const CO_CUSTOMER = '573006667788';
const CO_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

beforeEach(function () {
    Storage::fake('local');
    config(['services.whatsapp.graph_version' => 'v20.0', 'ai.agent.primary.api_key' => 'sk-test']);
    approvedReportTemplate();

    Http::fake(function (HttpRequest $r) {
        $url = $r->url();
        $path = (string) parse_url($url, PHP_URL_PATH);

        return match (true) {
            str_contains($url, 'lookaside.fbsbx.com') => Http::response(base64_decode(CO_PNG), 200, ['Content-Type' => 'image/png']),
            str_ends_with($path, '/messages') => Http::response(['messages' => [['id' => 'wamid.co.' . uniqid('', true)]]]),
            str_ends_with($path, '/media') => Http::response(['id' => 'upload' . uniqid()]),
            default => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1']),
        };
    });

    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller Coherencia']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => CO_MECHANIC, 'name' => 'Luis']);
    $this->mechanic2 = StoreManager::create(['store_id' => $this->store->id, 'phone' => CO_MECHANIC_2, 'name' => 'Ana']);
    $this->actor = WorkOrderActor::whatsapp($this->mechanic);
});

/** Mensaje del mecánico procesado por la IA con un guion (herramienta y luego texto). */
function coAgent(string $phone, string $text, array $script): ScriptedAIProvider
{
    $provider = new ScriptedAIProvider('openai', ...$script);
    app()->instance(AIProviderInterface::class, $provider);
    app()->call([new ProcessWhatsAppMessage($phone, $text, 'wamid.' . uniqid('', true)), 'handle']);

    return $provider;
}

function coPress(string $phone, string $replyId): void
{
    app()->call([new ProcessWhatsAppMessage($phone, null, 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

function coPhoto(string $phone, ?string $caption = null): void
{
    app()->call([new ProcessWhatsAppMessage($phone, $caption, 'wamid.in.' . uniqid('', true), 'image', 'mid' . uniqid(), null, 'image/png'), 'handle']);
}

function coSent(string $phone): Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/messages') && ($r->data()['to'] ?? null) === $phone)
        ->map(fn ($p) => $p[0]->data())->values();
}

function coBody(array $message): string
{
    return match ($message['type']) {
        'interactive' => $message['interactive']['body']['text'],
        'text' => $message['text']['body'],
        default => '[' . $message['type'] . ']',
    };
}

function coOptions(array $message): array
{
    $i = $message['interactive'];

    return $i['type'] === 'list'
        ? array_column($i['action']['sections'][0]['rows'], 'id')
        : array_column(array_column($i['action']['buttons'], 'reply'), 'id');
}

function coTitles(array $message): array
{
    $i = $message['interactive'];

    return $i['type'] === 'list'
        ? array_column($i['action']['sections'][0]['rows'], 'title')
        : array_column(array_column($i['action']['buttons'], 'reply'), 'title');
}

function coOpen(string $plate, array $overrides = []): WorkOrder
{
    return app(WorkOrderService::class)->register(test()->actor, ['plate' => $plate, ...$overrides])->order;
}

// ── H-03 ─────────────────────────────────────────────────────────────────

it('H-03: crear una propuesta produce UNA respuesta (la vista previa completa con total); el texto de la IA no se envía ni se guarda', function () {
    $before = coSent(CO_MECHANIC)->count();

    coAgent(CO_MECHANIC, 'HSZ039 frenos 30 mil y alineación 30 mil', [
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'plate' => 'HSZ039', 'services' => [['description' => 'Frenos', 'cost' => 30000], ['description' => 'Alineación', 'cost' => 30000]]]),
        ScriptedAIProvider::text('Creé la propuesta. Total: —. Revisa la vista previa.'),
    ]);

    $turn = coSent(CO_MECHANIC)->slice($before)->values();
    $draft = WorkOrderDraft::sole();

    expect($turn)->toHaveCount(1)
        ->and($turn[0]['type'])->toBe('interactive')
        ->and(coBody($turn[0]))->toContain('Total: $60.000')->toContain("Propuesta #{$draft->id}")
        ->and(coTitles($turn[0]))->toBe(['Abrir orden', 'Corregir', 'Cancelar'])
        ->and(WhatsAppMessage::where('content', 'like', '%Creé la propuesta%')->exists())->toBeFalse();
});

it('H-03: la herramienta que envía sus propios botones (autorización) no produce otro mensaje de la IA', function () {
    $order = coOpen('ABC123', ['customer_phone' => CO_CUSTOMER, 'services' => [['description' => 'Aceite']]]);
    $before = coSent(CO_MECHANIC)->count();

    coAgent(CO_MECHANIC, 'pídele autorización', [
        ScriptedAIProvider::tool(WorkshopTools::REQUEST_AUTHORIZATION, ['order_id' => $order->id]),
        ScriptedAIProvider::text('Te envié los botones para la autorización.'),
    ]);

    $turn = coSent(CO_MECHANIC)->slice($before)->values();
    expect($turn)->toHaveCount(1)->and($turn[0]['type'])->toBe('interactive');
});

it('H-03: una consulta sin mensaje propio del sistema sí envía la respuesta de la IA', function () {
    coOpen('ABC123', ['services' => [['description' => 'Aceite']]]);

    coAgent(CO_MECHANIC, '¿qué órdenes hay de ABC123?', [
        ScriptedAIProvider::tool(WorkshopTools::FIND_WORK_ORDERS, ['plate' => 'ABC123']),
        ScriptedAIProvider::text('Hay 1 orden abierta de ABC123.'),
    ]);

    expect(coBody(coSent(CO_MECHANIC)->last()))->toBe('Hay 1 orden abierta de ABC123.');
});

it('H-03: una propuesta incompleta (sin vista previa) deja que la IA pida lo que falta', function () {
    coAgent(CO_MECHANIC, 'frenos 30 mil', [
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'services' => [['description' => 'Frenos', 'cost' => 30000]]]),
        ScriptedAIProvider::text('¿Cuál es la placa?'),
    ]);

    expect(coBody(coSent(CO_MECHANIC)->last()))->toBe('¿Cuál es la placa?');
});

// ── H-09 ─────────────────────────────────────────────────────────────────

it('H-09: «Corregir» o «Cancelar» de una propuesta ya aprobada identifica la orden generada', function () {
    $draft = app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'HSZ039'])->draft;
    coPress(CO_MECHANIC, "wod:ok:{$draft->id}:{$draft->version}");
    $order = WorkOrder::sole();

    coPress(CO_MECHANIC, "wod:edit:{$draft->id}:{$draft->version}");
    expect(coBody(coSent(CO_MECHANIC)->last()))->toContain("La propuesta #{$draft->id} ya se usó para abrir la Orden #{$order->id} (HSZ039)");

    coPress(CO_MECHANIC, "wod:ok:{$draft->id}:{$draft->version}");
    expect(coBody(coSent(CO_MECHANIC)->last()))->toContain("ya se usó para abrir la Orden #{$order->id}")->toContain('No se creó otra orden')
        ->and(WorkOrder::count())->toBe(1);
});

it('H-09: el botón de una propuesta cancelada explica la cancelación y cómo continuar', function () {
    $draft = app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'HSZ039'])->draft;
    coPress(CO_MECHANIC, "wod:no:{$draft->id}:{$draft->version}");

    coPress(CO_MECHANIC, "wod:ok:{$draft->id}:{$draft->version}");

    expect(coBody(coSent(CO_MECHANIC)->last()))->toContain("La propuesta #{$draft->id} fue cancelada y no abrió ninguna orden")->toContain('propuesta nueva')
        ->and(WorkOrder::count())->toBe(0);
});

it('H-09: el botón de una propuesta vencida explica el vencimiento y cómo generar otra', function () {
    $draft = app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'HSZ039'])->draft;
    $this->travel(WorkOrderDraft::TTL_HOURS + 1)->hours();

    coPress(CO_MECHANIC, "wod:ok:{$draft->id}:{$draft->version}");

    expect(coBody(coSent(CO_MECHANIC)->last()))->toContain("La propuesta #{$draft->id} venció sin abrirse")->toContain('propuesta nueva')
        ->and(WorkOrder::count())->toBe(0);
});

// ── H-10 ─────────────────────────────────────────────────────────────────

it('H-10: autorizar con la orden abierta registra la declaración, no crea entrega y ofrece finalizar; al finalizar se ofrece el envío', function () {
    $order = coOpen('HSZ039', ['customer_phone' => CO_CUSTOMER, 'services' => [['description' => 'Frenos', 'cost' => 30000]]]);
    app(\App\Services\Workshop\WorkshopButtonHandler::class)->sendAuthorizationPrompt($order, CO_MECHANIC);
    $prompt = coSent(CO_MECHANIC)->last();

    expect(coTitles($prompt))->toBe(['Autorizó el envío', 'No enviar'])
        ->and(coBody($prompt))->toContain('Declararlo no envía nada');

    coPress(CO_MECHANIC, coOptions($prompt)[0]);
    [$reply, $finalize] = coSent(CO_MECHANIC)->slice(-2)->values()->all();

    expect($order->fresh()->report_authorization_id)->not->toBeNull()
        ->and(WorkOrderReportDelivery::count())->toBe(0)
        ->and(coSent(CO_CUSTOMER))->toHaveCount(0)
        ->and(coBody($reply))->toContain('Autorización registrada')->toContain('No se envió nada')
        ->and(coTitles($finalize))->toBe(['Finalizar', 'Seguir editando'])
        ->and(coOptions($finalize)[0])->toBe("wof:y:{$order->id}:{$order->fresh()->revision}");

    coPress(CO_MECHANIC, coOptions($finalize)[0]);
    $send = coSent(CO_MECHANIC)->last();

    expect($order->fresh()->status)->toBe(WorkOrder::STATUS_FINALIZED)
        ->and(WorkOrderReportDelivery::count())->toBe(0)
        ->and(coTitles($send)[0])->toBe('Enviar informe');

    coPress(CO_MECHANIC, coOptions($send)[0]);

    expect($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT)->and(coSent(CO_CUSTOMER))->toHaveCount(1);
});

it('H-10: con la orden abierta y sin trabajos no ofrece finalizar (no se puede) y explica el siguiente paso', function () {
    $order = coOpen('HSZ039', ['customer_phone' => CO_CUSTOMER]);

    coPress(CO_MECHANIC, "woa:yes:{$order->id}:" . CO_CUSTOMER);

    expect(coSent(CO_MECHANIC)->last()['type'])->toBe('text')
        ->and(coBody(coSent(CO_MECHANIC)->last()))->toContain('aún no tiene trabajos')
        ->and(WorkOrderReportDelivery::count())->toBe(0);
});

// ── H-12 ─────────────────────────────────────────────────────────────────

it('H-12: los textos nombran el botón real: «Abrir orden», «Abrir otra» si ya hay una abierta, y nunca «Aprobar»', function () {
    $provider = coAgent(CO_MECHANIC, 'HSZ039 frenos', [
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'plate' => 'HSZ039', 'services' => [['description' => 'Frenos']]]),
        ScriptedAIProvider::text('ok'),
    ]);
    $tool = collect(end($provider->calls)['messages'])->where('role', 'tool')->first()['content'];
    $draft = WorkOrderDraft::sole();

    expect($tool)->toContain('«Abrir orden»')->not->toContain('Aprobar');

    coPress(CO_MECHANIC, "wod:edit:{$draft->id}:{$draft->version}");
    expect(coBody(coSent(CO_MECHANIC)->last()))->toContain('abrir la orden')->not->toContain('aprobar');

    // Con una orden abierta de la placa, el botón y el texto dicen «Abrir otra».
    coOpen('XYZ789');
    $second = app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'XYZ789'])->draft;
    app(WorkOrderDraftService::class)->sendPreview($second, CO_MECHANIC);
    $preview = coSent(CO_MECHANIC)->last();

    expect(coTitles($preview)[0])->toBe('Abrir otra')
        ->and(coBody($preview))->toContain('«Abrir otra» la deja ABIERTA')
        ->and(coSent(CO_MECHANIC)->map(fn ($m) => coBody($m))->filter(fn ($t) => str_contains($t, 'Aprobar')))->toBeEmpty();
});

// ── H-14 ─────────────────────────────────────────────────────────────────

it('H-14: dos fotos sin placa y luego «relaciona estas imágenes a HSZ039» por audio: usa las pendientes, sin pedir reenviarlas, y asocia solo con el botón', function () {
    $order = coOpen('HSZ039', ['services' => [['description' => 'Frenos']]]);
    coOpen('ABC123');
    coPhoto(CO_MECHANIC);
    coPhoto(CO_MECHANIC);
    [$first, $second] = WorkOrderPhoto::orderBy('id')->get()->all();
    $oldVehicleButton = coOptions(coSent(CO_MECHANIC)->last())[0];
    $before = coSent(CO_MECHANIC)->count();

    expect([$first->plate, $second->plate])->toBe([null, null]);

    coAgent(CO_MECHANIC, 'Relaciona estas imágenes a la orden de trabajo de la placa HSZ039', [
        ScriptedAIProvider::tool(WorkshopTools::ASSOCIATE_PENDING_PHOTOS, ['plate' => 'HSZ039']),
        ScriptedAIProvider::text('Reenvía las fotos con la placa HSZ039 en el texto.'),
    ]);

    $turn = coSent(CO_MECHANIC)->slice($before)->values();
    expect($turn)->toHaveCount(1)
        ->and(coBody($turn[0]))->toContain("2 fotos (#{$first->id} y #{$second->id}) · HSZ039")->toContain("Orden #{$order->id}")->not->toContain('Reenvía')
        ->and(coOptions($turn[0])[0])->toBe("wop:a:{$second->id}:{$order->id}:b")
        ->and(WorkOrderPhoto::where('status', WorkOrderPhoto::STATUS_PENDING)->count())->toBe(2);

    coPress(CO_MECHANIC, coOptions($turn[0])[0]);

    expect(WorkOrderPhoto::where('work_order_id', $order->id)->where('status', WorkOrderPhoto::STATUS_ATTACHED)->count())->toBe(2);

    // El botón anterior de elegir vehículo ya no es válido: se rechaza y se explica.
    coPress(CO_MECHANIC, $oldVehicleButton);
    expect(coBody(coSent(CO_MECHANIC)->last()))->toContain('ya está asociada a la orden')->toContain('No se cambió nada')
        ->and(WorkOrderPhoto::where('work_order_id', $order->id)->count())->toBe(2);
});

it('H-14: con varias órdenes abiertas de la placa pide elegir explícitamente', function () {
    $a = coOpen('HSZ039');
    $b = coOpen('HSZ039');
    coPhoto(CO_MECHANIC);
    $photo = WorkOrderPhoto::sole();

    coAgent(CO_MECHANIC, 'asocia la foto a HSZ039', [
        ScriptedAIProvider::tool(WorkshopTools::ASSOCIATE_PENDING_PHOTOS, ['plate' => 'HSZ039']),
        ScriptedAIProvider::text('Listo.'),
    ]);

    $last = coSent(CO_MECHANIC)->last();
    expect(coBody($last))->toContain('Hay 2 órdenes abiertas de HSZ039')
        ->and(array_slice(coOptions($last), 0, 2))->toBe(["wop:a:{$photo->id}:{$a->id}:b", "wop:a:{$photo->id}:{$b->id}:b"])
        ->and($photo->fresh()->status)->toBe(WorkOrderPhoto::STATUS_PENDING)
        ->and(coSent(CO_MECHANIC)->map(fn ($m) => coBody($m))->contains('Listo.'))->toBeFalse();
});

it('H-14: sin órdenes abiertas de esa placa las fotos siguen pendientes y se explica, sin pedir reenviarlas', function () {
    coPhoto(CO_MECHANIC);

    coAgent(CO_MECHANIC, 'son de HSZ039', [
        ScriptedAIProvider::tool(WorkshopTools::ASSOCIATE_PENDING_PHOTOS, ['plate' => 'HSZ039']),
        ScriptedAIProvider::text('ok'),
    ]);

    expect(coBody(coSent(CO_MECHANIC)->last()))->toContain('no hay órdenes abiertas de HSZ039')->toContain('No hace falta reenviarlas')
        ->and(WorkOrderPhoto::sole()->only(['status', 'plate']))->toBe(['status' => WorkOrderPhoto::STATUS_PENDING, 'plate' => null]);
});

it('H-14: sin fotos pendientes lo dice y da el siguiente paso', function () {
    coOpen('HSZ039');

    coAgent(CO_MECHANIC, 'asocia las fotos a HSZ039', [
        ScriptedAIProvider::tool(WorkshopTools::ASSOCIATE_PENDING_PHOTOS, ['plate' => 'HSZ039']),
        ScriptedAIProvider::text('ok'),
    ]);

    expect(coBody(coSent(CO_MECHANIC)->last()))->toContain('No hay fotos pendientes en el taller para asociar a HSZ039');
});

// ── H-15 ─────────────────────────────────────────────────────────────────

it('H-15: ver las fotos de una orden envía las imágenes y UN mensaje final; sin confirmación genérica de la IA', function () {
    $order = coOpen('HSZ039', ['services' => [['description' => 'Frenos']]]);
    coPhoto(CO_MECHANIC, 'HSZ039');
    coPhoto(CO_MECHANIC);
    $anchor = WorkOrderPhoto::latest('id')->first();
    coPress(CO_MECHANIC, "wop:a:{$anchor->id}:{$order->id}:b");
    $before = coSent(CO_MECHANIC)->count();

    coAgent(CO_MECHANIC, 'Muéstrame las fotos asociadas a la orden de la placa HSZ039', [
        ScriptedAIProvider::tool(WorkshopTools::SHOW_ORDER_PHOTOS, ['plate' => 'HSZ039']),
        ScriptedAIProvider::text('He enviado las fotos asociadas a la Orden. Si necesitas algo más, házmelo saber.'),
    ]);

    $turn = coSent(CO_MECHANIC)->slice($before)->values();
    expect($turn->pluck('type')->all())->toBe(['image', 'image', 'interactive'])
        ->and(coBody($turn[2]))->toContain("Orden #{$order->id} (HSZ039): 2 fotos")
        ->and(WhatsAppMessage::where('content', 'like', '%He enviado las fotos%')->exists())->toBeFalse();
});

// ── Cierre E0 ────────────────────────────────────────────────────────────

/** Orden finalizada con el informe ya enviado al cliente (flujo real de botones). */
function coSentReport(string $plate): WorkOrder
{
    $order = coOpen($plate, ['customer_phone' => CO_CUSTOMER, 'services' => [['description' => 'Frenos', 'cost' => 30000]]]);
    coPress(CO_MECHANIC, "woa:yes:{$order->id}:" . CO_CUSTOMER);
    coPress(CO_MECHANIC, coOptions(coSent(CO_MECHANIC)->last())[0]); // Finalizar
    coPress(CO_MECHANIC, coOptions(coSent(CO_MECHANIC)->last())[0]); // Enviar informe

    expect($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT);

    return $order->fresh();
}

it('cierre H-03: pregunta + acción en un mismo mensaje: la acción recibe UN mensaje del sistema y la pregunta su respuesta, sin confirmar la acción', function () {
    coOpen('ABC123', ['services' => [['description' => 'Aceite']]]);
    $before = coSent(CO_MECHANIC)->count();

    $provider = coAgent(CO_MECHANIC, 'HSZ039 frenos 30 mil. ¿Y cuántas órdenes tiene ABC123?', [
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'plate' => 'HSZ039', 'services' => [['description' => 'Frenos', 'cost' => 30000]]]),
        ScriptedAIProvider::tool(WorkshopTools::FIND_WORK_ORDERS, ['plate' => 'ABC123']),
        ScriptedAIProvider::text(WorkshopTools::SEPARATE_ANSWER . ' ABC123 tiene 1 orden abierta.'),
    ]);

    $turn = coSent(CO_MECHANIC)->slice($before)->values();
    $tools = collect(end($provider->calls)['messages'])->where('role', 'tool')->values();

    expect($turn)->toHaveCount(2)
        ->and($turn[0]['type'])->toBe('interactive')
        ->and(coBody($turn[0]))->toContain('Total: $30.000')
        ->and(coBody($turn[1]))->toBe('ABC123 tiene 1 orden abierta.')
        // La regla llega solo con la herramienta que entrega su propio mensaje.
        ->and($tools[0]['content'])->toContain('reply_rule')
        ->and($tools[1]['content'])->not->toContain('reply_rule');
});

it('cierre H-03: sin la marca el texto de la IA sigue sin enviarse; sin mensaje del sistema la marca nunca se envía literal', function () {
    $before = coSent(CO_MECHANIC)->count();

    coAgent(CO_MECHANIC, 'HSZ039 frenos', [
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'plate' => 'HSZ039', 'services' => [['description' => 'Frenos']]]),
        ScriptedAIProvider::text('Listo, te envié la propuesta.'),
    ]);
    expect(coSent(CO_MECHANIC)->slice($before))->toHaveCount(1);

    coAgent(CO_MECHANIC, '¿hola?', [ScriptedAIProvider::text(WorkshopTools::SEPARATE_ANSWER . ' Hola, ¿en qué te ayudo?')]);
    expect(coBody(coSent(CO_MECHANIC)->last()))->toBe('Hola, ¿en qué te ayudo?');
});

it('cierre informes: informe ya enviado → una sola respuesta (estado + «Reenviar informe»); la IA no agrega otra ni crea entrega', function () {
    $order = coSentReport('HSZ039');
    $deliveries = WorkOrderReportDelivery::count();
    $before = coSent(CO_MECHANIC)->count();

    coAgent(CO_MECHANIC, 'envía el informe de la orden ' . $order->id, [
        ScriptedAIProvider::tool(WorkshopTools::SEND_REPORT, ['order_id' => $order->id]),
        ScriptedAIProvider::text('El informe ya se había enviado; te mandé el botón para reenviarlo.'),
    ]);

    $turn = coSent(CO_MECHANIC)->slice($before)->values();
    expect($turn)->toHaveCount(1)
        ->and(coBody($turn[0]))->toContain('ya se envió')
        ->and(coTitles($turn[0]))->toBe(['Reenviar informe'])
        ->and(WorkOrderReportDelivery::count())->toBe($deliveries)
        ->and(coSent(CO_CUSTOMER))->toHaveCount(1);
});

it('cierre informes: falta la autorización → una sola respuesta con el motivo y los botones para declararla; nada se envía', function () {
    $order = coOpen('HSZ039', ['customer_phone' => CO_CUSTOMER, 'services' => [['description' => 'Frenos']]]);
    app(\App\Services\Workshop\WorkOrderService::class)->finalize($order, $this->actor, $order->revision);
    $before = coSent(CO_MECHANIC)->count();

    coAgent(CO_MECHANIC, 'envía el informe', [
        ScriptedAIProvider::tool(WorkshopTools::SEND_REPORT, ['order_id' => $order->id]),
        ScriptedAIProvider::text('Falta la autorización; te envié los botones.'),
    ]);

    $turn = coSent(CO_MECHANIC)->slice($before)->values();
    expect($turn)->toHaveCount(1)
        ->and(coBody($turn[0]))->toContain('No se envió el informe: falta declarar')->toContain("Orden #{$order->id}")
        ->and(coTitles($turn[0]))->toBe(['Autorizó el envío', 'No enviar'])
        ->and(WorkOrderReportDelivery::count())->toBe(0)
        ->and(coSent(CO_CUSTOMER))->toHaveCount(0);
});

it('cierre informes: si el cliente revocó, no se ofrecen botones que no lo resuelven: la IA explica el motivo (una respuesta)', function () {
    $order = coSentReport('HSZ039');
    app(\App\Services\Identity\ConsentService::class)->revoke(CO_CUSTOMER, \App\Models\ContactConsent::PURPOSE_WORK_NOTIFICATIONS, \App\Models\ContactConsent::SOURCE_WHATSAPP);
    app(\App\Services\Workshop\WorkOrderService::class)->updateCustomer($order, $this->actor, ['customer_phone' => CO_CUSTOMER, 'customer_name' => 'Otro nombre']);
    $before = coSent(CO_MECHANIC)->count();

    $provider = coAgent(CO_MECHANIC, 'envía el informe', [
        ScriptedAIProvider::tool(WorkshopTools::SEND_REPORT, ['order_id' => $order->id]),
        ScriptedAIProvider::text('El cliente pidió no recibir comunicaciones; no se envió.'),
    ]);

    $turn = coSent(CO_MECHANIC)->slice($before)->values();
    $tool = collect(end($provider->calls)['messages'])->where('role', 'tool')->first()['content'];

    expect($turn)->toHaveCount(1)
        ->and($turn[0]['type'])->toBe('text')
        ->and(coBody($turn[0]))->toBe('El cliente pidió no recibir comunicaciones; no se envió.')
        ->and($tool)->toContain('pidió directamente no recibir')->not->toContain('reply_rule');
});

it('cierre H-14: «estas imágenes» = el último envío del gestor; nunca las pendientes de otro gestor aunque tengan esa placa', function () {
    $order = coOpen('HSZ039', ['services' => [['description' => 'Frenos']]]);
    coPhoto(CO_MECHANIC_2, 'HSZ039');
    $foreign = WorkOrderPhoto::sole();
    $this->travel(10)->minutes();
    coPhoto(CO_MECHANIC);
    coPhoto(CO_MECHANIC);
    $own = WorkOrderPhoto::where('sender_phone', CO_MECHANIC)->orderBy('id')->get();
    $before = coSent(CO_MECHANIC)->count();

    coAgent(CO_MECHANIC, 'relaciona estas imágenes a HSZ039', [
        ScriptedAIProvider::tool(WorkshopTools::ASSOCIATE_PENDING_PHOTOS, ['plate' => 'HSZ039']),
        ScriptedAIProvider::text('ok'),
    ]);

    $turn = coSent(CO_MECHANIC)->slice($before)->values();
    expect($turn)->toHaveCount(1)
        ->and(coBody($turn[0]))->toContain("2 fotos (#{$own[0]->id} y #{$own[1]->id}) · HSZ039")->not->toContain("Foto #{$foreign->id}")->not->toContain("y #{$foreign->id})")
        ->and(coOptions($turn[0])[0])->toBe("wop:a:{$own[1]->id}:{$order->id}:b");

    coPress(CO_MECHANIC, coOptions($turn[0])[0]);

    expect(WorkOrderPhoto::where('work_order_id', $order->id)->pluck('id')->sort()->values()->all())->toBe($own->pluck('id')->all())
        ->and($foreign->fresh()->status)->toBe(WorkOrderPhoto::STATUS_PENDING);
});

it('cierre H-14: si el gestor no tiene pendientes propias no toma las de otro: envía la lista para elegir y no cambia nada', function () {
    coOpen('HSZ039');
    coPhoto(CO_MECHANIC_2);
    $foreign = WorkOrderPhoto::sole();
    $before = coSent(CO_MECHANIC)->count();

    coAgent(CO_MECHANIC, 'asocia estas fotos a HSZ039', [
        ScriptedAIProvider::tool(WorkshopTools::ASSOCIATE_PENDING_PHOTOS, ['plate' => 'HSZ039']),
        ScriptedAIProvider::text('ok'),
    ]);

    $turn = coSent(CO_MECHANIC)->slice($before)->values();
    expect($turn)->toHaveCount(1)
        ->and(coOptions($turn[0]))->toContain("wop:p:{$foreign->id}")
        ->and($foreign->fresh()->only(['status', 'plate']))->toBe(['status' => WorkOrderPhoto::STATUS_PENDING, 'plate' => null]);
});

it('cierre H-14: varios envíos pendientes sin placa del gestor → pide elegir el envío y no elige ni cambia nada; luego asocia solo el elegido', function () {
    $order = coOpen('HSZ039', ['services' => [['description' => 'Frenos']]]);
    coPhoto(CO_MECHANIC);
    $old = WorkOrderPhoto::sole();
    $this->travel(10)->minutes();
    coPhoto(CO_MECHANIC);
    $new = WorkOrderPhoto::latest('id')->first();
    $before = coSent(CO_MECHANIC)->count();

    coAgent(CO_MECHANIC, 'relaciona estas imágenes a HSZ039', [
        ScriptedAIProvider::tool(WorkshopTools::ASSOCIATE_PENDING_PHOTOS, ['plate' => 'HSZ039']),
        ScriptedAIProvider::text('ok'),
    ]);

    $turn = coSent(CO_MECHANIC)->slice($before)->values();
    expect($turn)->toHaveCount(1)
        ->and(coBody($turn[0]))->toContain('Tienes 2 envíos de fotos pendientes')->toContain('no cambié nada')
        ->and(coOptions($turn[0]))->toBe(["wop:x:{$new->id}:b", "wop:x:{$old->id}:b"])
        ->and(WorkOrderPhoto::whereNotNull('plate')->count())->toBe(0);

    // Elige el envío antiguo → elige el vehículo → confirma: solo ese se asocia.
    coPress(CO_MECHANIC, "wop:x:{$old->id}:b");
    $vehicle = collect(coOptions(coSent(CO_MECHANIC)->last()))->first(fn ($id) => str_starts_with($id, "wop:v:{$old->id}:"));
    coPress(CO_MECHANIC, $vehicle);
    expect(WorkOrderPhoto::where('status', WorkOrderPhoto::STATUS_ATTACHED)->count())->toBe(0);

    coPress(CO_MECHANIC, "wop:a:{$old->id}:{$order->id}:b");

    expect($old->fresh()->work_order_id)->toBe($order->id)
        ->and($new->fresh()->only(['status', 'plate']))->toBe(['status' => WorkOrderPhoto::STATUS_PENDING, 'plate' => null]);
});

it('cierre H-14: si el último envío ya está identificado con otra placa no se sobrescribe; se explica y no cambia nada', function () {
    coOpen('HSZ039');
    coOpen('XYZ789');
    coPhoto(CO_MECHANIC, 'XYZ789');
    $before = coSent(CO_MECHANIC)->count();

    coAgent(CO_MECHANIC, 'asocia las fotos a HSZ039', [
        ScriptedAIProvider::tool(WorkshopTools::ASSOCIATE_PENDING_PHOTOS, ['plate' => 'HSZ039']),
        ScriptedAIProvider::text('ok'),
    ]);

    $turn = coSent(CO_MECHANIC)->slice($before)->values();
    expect($turn)->toHaveCount(1)
        ->and(coBody($turn[0]))->toContain('ya está identificada como XYZ789, no como HSZ039')->toContain('No se cambió nada')
        ->and(WorkOrderPhoto::sole()->only(['status', 'plate']))->toBe(['status' => WorkOrderPhoto::STATUS_PENDING, 'plate' => 'XYZ789'])
        ->and(\App\Models\WorkOrderPhotoEvent::where('event', \App\Models\WorkOrderPhotoEvent::PLATE_SET)->count())->toBe(0);
});

it('cierre H-14: placa inválida no cambia nada; la confirmación de otro taller se rechaza y nada se asocia sin el botón', function () {
    $order = coOpen('HSZ039');
    coPhoto(CO_MECHANIC);
    $photo = WorkOrderPhoto::sole();

    $provider = coAgent(CO_MECHANIC, 'asocia las fotos a la placa 12', [
        ScriptedAIProvider::tool(WorkshopTools::ASSOCIATE_PENDING_PHOTOS, ['plate' => '12']),
        ScriptedAIProvider::text('¿Me confirmas la placa?'),
    ]);
    expect(collect(end($provider->calls)['messages'])->where('role', 'tool')->first()['content'])->toContain('invalid_plate')
        ->and($photo->fresh()->plate)->toBeNull();

    coAgent(CO_MECHANIC, 'asocia las fotos a HSZ039', [
        ScriptedAIProvider::tool(WorkshopTools::ASSOCIATE_PENDING_PHOTOS, ['plate' => 'HSZ039']),
        ScriptedAIProvider::text('ok'),
    ]);
    expect($photo->fresh()->only(['status', 'plate']))->toBe(['status' => WorkOrderPhoto::STATUS_PENDING, 'plate' => 'HSZ039']);

    // Gestor de OTRO taller con el botón de confirmación: rechazado.
    $otherStore = Store::factory()->subscribed()->create();
    StoreManager::create(['store_id' => $otherStore->id, 'phone' => '573107777777', 'name' => 'Ajeno']);
    coPress('573107777777', "wop:a:{$photo->id}:{$order->id}:b");

    expect($photo->fresh()->status)->toBe(WorkOrderPhoto::STATUS_PENDING)
        ->and(coBody(coSent('573107777777')->last()))->toContain('ya no está disponible');

    coPress(CO_MECHANIC, "wop:a:{$photo->id}:{$order->id}:b");
    expect($photo->fresh()->work_order_id)->toBe($order->id);
});
