<?php

/*
 * E2 — selección, continuidad y respuestas del backend.
 *
 * H-06 el selector del contacto no mezcla la propuesta en foco con órdenes
 *      de otras placas ni ofrece órdenes finalizadas; sin foco: la orden en
 *      que se trabaja o las abiertas agrupadas por placa.
 * H-08 «Propuesta #X» → «Orden #Y»: el vínculo se anuncia y se conserva.
 * H-11 las consultas traen status_label / report_status_label / next_steps
 *      calculados por el backend.
 * H-13 resultados normalizados {status, message, next_steps, refs}.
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

const E2_MECHANIC = '573109999991';
const E2_CUSTOMER = '573009998877';

beforeEach(function () {
    config(['services.whatsapp.graph_version' => 'v20.0', 'ai.agent.primary.api_key' => 'sk-test']);
    Http::fake(fn () => Http::response(['messages' => [['id' => 'wamid.e2.' . uniqid('', true)]]]));

    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller E2']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => E2_MECHANIC, 'name' => 'Luis']);
    $this->actor = WorkOrderActor::whatsapp($this->mechanic);
});

function e2Agent(string $text, array $script): ScriptedAIProvider
{
    $provider = new ScriptedAIProvider('openai', ...$script);
    app()->instance(AIProviderInterface::class, $provider);
    app()->call([new ProcessWhatsAppMessage(E2_MECHANIC, $text, 'wamid.' . uniqid('', true)), 'handle']);

    return $provider;
}

function e2Press(string $replyId): void
{
    app()->call([new ProcessWhatsAppMessage(E2_MECHANIC, 'opción', 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

function e2Share(string $phone, ?string $name = 'Erika'): void
{
    $contact = ['name' => $name ? ['formatted_name' => $name] : [], 'phones' => [['phone' => $phone]]];
    app()->call([new ProcessWhatsAppMessage(E2_MECHANIC, null, 'wamid.' . uniqid('', true), 'contacts', null, null, null, WorkshopContactHandler::sanitize([$contact])), 'handle']);
}

function e2Last(): array
{
    return Http::recorded(fn (HttpRequest $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/messages') && ($r->data()['to'] ?? null) === E2_MECHANIC)
        ->map(fn ($p) => $p[0]->data())->values()->last();
}

function e2Body(array $m): string
{
    return $m['type'] === 'interactive' ? $m['interactive']['body']['text'] : ($m['text']['body'] ?? '');
}

/** Filas de la lista: id => título. */
function e2Rows(array $m): array
{
    $rows = $m['interactive']['action']['sections'][0]['rows'];

    return array_combine(array_column($rows, 'id'), array_column($rows, 'title'));
}

function e2Results(ScriptedAIProvider $provider): array
{
    return collect(end($provider->calls)['messages'])->where('role', 'tool')->map(fn ($m) => json_decode($m['content'], true))->values()->all();
}

function e2Order(string $plate, array $extra = []): WorkOrder
{
    return app(WorkOrderService::class)->register(test()->actor, ['plate' => $plate, ...$extra])->order;
}

function e2Finalized(string $plate): WorkOrder
{
    $order = e2Order($plate, ['services' => [['description' => 'Aceite']]]);

    return app(WorkOrderService::class)->finalize($order, test()->actor, $order->revision)->order;
}

// ── H-06 ─────────────────────────────────────────────────────────────────

it('H-06: con una propuesta en foco el selector ofrece SOLO esa propuesta (ni otras placas ni finalizadas)', function () {
    $finalized = e2Finalized('FIN111');
    $other = e2Order('ABC123');
    $draft = app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'HSZ039'])->draft;

    e2Share('+57 300 784 0549');
    $last = e2Last();
    $ids = array_keys(e2Rows($last));

    expect($ids)->toHaveCount(2)
        ->and($ids[0])->toContain(":d{$draft->id}:")
        ->and(e2Rows($last)[$ids[0]])->toStartWith("Propuesta #{$draft->id} · HSZ039")
        ->and($ids[1])->toStartWith('woc:x:')
        ->and(implode(' ', $ids))->not->toContain(":o{$other->id}:")->not->toContain(":o{$finalized->id}:")
        ->and(e2Body($last))->toContain('propuesta en curso')->toContain('aún no es una orden');
});

it('H-06: sin propuesta en foco, la orden abierta en la que el gestor acaba de trabajar es el único destino', function () {
    e2Finalized('FIN111');
    e2Order('ABC123');
    $this->travel(WorkshopContactHandler::TTL_MINUTES + 1)->minutes();
    $current = e2Order('HSZ039');

    e2Share('+57 300 784 0549');
    $last = e2Last();

    expect(array_keys(e2Rows($last)))->toHaveCount(2)
        ->and(array_keys(e2Rows($last))[0])->toContain(":o{$current->id}:")
        ->and(array_values(e2Rows($last))[0])->toStartWith("Orden #{$current->id} · HSZ039")
        ->and($last['interactive']['action']['sections'][0]['rows'][0]['description'])->toStartWith("Orden #{$current->id} · HSZ039 · abierta")
        ->and(e2Body($last))->toContain("¿Lo asigno a la Orden #{$current->id} (HSZ039)");
});

it('H-06: sin foco ni orden reciente, solo órdenes ABIERTAS agrupadas por placa con selección explícita; nunca las finalizadas', function () {
    $finalized = e2Finalized('FIN111');
    $z = e2Order('ZZZ999');
    $a1 = e2Order('ABC123');
    $a2 = e2Order('ABC123');
    $this->travel(WorkshopContactHandler::TTL_MINUTES + 1)->minutes();

    e2Share('+57 300 784 0549');
    $last = e2Last();
    $ids = array_keys(e2Rows($last));

    expect($ids)->toHaveCount(4)
        // Agrupadas por placa: ABC123 (dos órdenes) y luego ZZZ999.
        ->and(array_slice($ids, 0, 3))->sequence(
            fn ($id) => $id->toContain(":o{$a1->id}:"),
            fn ($id) => $id->toContain(":o{$a2->id}:"),
            fn ($id) => $id->toContain(":o{$z->id}:"),
        )
        ->and(implode(' ', $ids))->not->toContain(":o{$finalized->id}:")->not->toContain(':d')
        ->and(e2Body($last))->toContain('Hay órdenes abiertas de 2 placas (ABC123, ZZZ999): elige la orden');

    // Elegir una asigna el teléfono solo a esa orden.
    e2Press($ids[2]);
    expect($z->fresh()->customer_phone)->toBe('573007840549')
        ->and($a1->fresh()->customer_phone)->toBeNull();
});

it('H-06: sin propuesta ni órdenes abiertas no ofrece finalizadas: explica cómo asignar el teléfono por mensaje', function () {
    $finalized = e2Finalized('FIN111');

    e2Share('+57 300 784 0549');

    expect(e2Last()['type'])->toBe('text')
        ->and(e2Body(e2Last()))->toContain('ni órdenes abiertas')->toContain('el teléfono de la orden #N es')
        ->and($finalized->fresh()->customer_phone)->toBeNull();
});

// ── H-08 ─────────────────────────────────────────────────────────────────

it('H-08: la vista previa es de la «Propuesta #X» (aún no es orden), al abrir se anuncia «La Propuesta #X abrió la Orden #Y» y la consulta conserva el vínculo', function () {
    $draft = app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'HSZ039', 'services' => [['description' => 'Frenos']]])->draft;
    app(WorkOrderDraftService::class)->sendPreview($draft, E2_MECHANIC);

    expect(e2Body(e2Last()))->toStartWith("📋 *Propuesta #{$draft->id}* · versión 1 — Vista previa (todavía NO es una orden)");

    e2Press("wod:ok:{$draft->id}:1");
    $order = WorkOrder::sole();

    expect(e2Body(e2Last()))->toContain("La Propuesta #{$draft->id} abrió la Orden #{$order->id} (HSZ039)")->toContain("Desde ahora es la Orden #{$order->id}")
        ->and($draft->fresh()->work_order_id)->toBe($order->id);

    $provider = e2Agent('¿qué órdenes tiene HSZ039?', [
        ScriptedAIProvider::tool(WorkshopTools::FIND_WORK_ORDERS, ['plate' => 'HSZ039']),
        ScriptedAIProvider::text('ok'),
    ]);
    $summary = e2Results($provider)[0]['data']['orders'][0];

    expect($summary)->toHaveKey('order_id', $order->id)->toHaveKey('label', "Orden #{$order->id}")->toHaveKey('proposal_id', $draft->id)
        ->and(end($provider->calls)['messages'][0]['content'])->toContain('Nunca uses el número de una propuesta como número de orden');
});

// ── H-11 ─────────────────────────────────────────────────────────────────

it('H-11: la consulta trae el estado interpretado y los siguientes pasos reales de cada orden (calculados por el backend)', function () {
    $open = e2Order('HSZ039', ['customer_phone' => E2_CUSTOMER, 'services' => [['description' => 'Frenos']]]);
    $empty = e2Order('ABC123');
    $finalized = e2Finalized('FIN111');
    $finalized->forceFill(['customer_phone' => E2_CUSTOMER])->save();
    app(WorkOrderService::class)->declareReportAuthorization($finalized->fresh(), $this->actor, \App\Services\Workshop\ReportAuthorizationEvidence::whatsappButton('wamid.a', 'woa:yes'), E2_CUSTOMER);
    $finalized->fresh()->forceFill(['report_status' => WorkOrder::REPORT_SENT])->save();

    $provider = e2Agent('órdenes del taller', [
        ScriptedAIProvider::tool(WorkshopTools::FIND_WORK_ORDERS, []),
        ScriptedAIProvider::text('ok'),
    ]);
    $byId = collect(e2Results($provider)[0]['data']['orders'])->keyBy('order_id');

    expect($byId[$open->id])->toMatchArray(['status_label' => 'Abierta', 'report_status_label' => 'Pendiente'])
        ->and($byId[$open->id]['next_steps'])->toContain('Finalizarla cuando termine la intervención')->toContain('Declarar si el cliente autorizó recibir el informe')
        ->and($byId[$empty->id]['next_steps'])->toContain('Agregar al menos un trabajo antes de finalizarla')->toContain('Agregar el teléfono del cliente para poder enviarle el informe')
        ->and($byId[$finalized->id])->toMatchArray(['status_label' => 'Finalizada', 'report_status_label' => 'Enviado'])
        ->and($byId[$finalized->id]['next_steps'])->toBe(['Informe enviado: reenviarlo solo si el mecánico lo pide', 'Una orden finalizada no admite cambios de trabajos'])
        ->and(end($provider->calls)['messages'][0]['content'])->toContain('status_label')->toContain('los pasos posibles solo los de next_steps');
});

// ── H-13 ─────────────────────────────────────────────────────────────────

it('H-13: los resultados de propuesta, finalización, cambios y cliente traen {status, message, next_steps, refs} del backend', function () {
    // Propuesta: refs.draft_id y pasos con el botón real.
    $provider = e2Agent('HSZ039 frenos', [
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'plate' => 'HSZ039', 'services' => [['description' => 'Frenos']]]),
        ScriptedAIProvider::text('ok'),
    ]);
    $draft = WorkOrderDraft::sole();
    $proposal = e2Results($provider)[0]['data'];

    expect($proposal)->toMatchArray(['status' => 'preview_queued', 'refs' => ['draft_id' => $draft->id]])
        ->and($proposal['message'])->toContain("Propuesta #{$draft->id}")->toContain('Todavía NO es una orden')
        ->and($proposal['next_steps'])->toBe(['Pulsar «Abrir orden» para abrir la orden', 'Escribir la corrección o pulsar «Corregir»', 'Pulsar «Cancelar» si no corresponde']);

    e2Press("wod:ok:{$draft->id}:1");
    $order = WorkOrder::sole();

    // Cambios a la orden abierta: refs.work_order_id (nunca draft_id).
    $provider = e2Agent('agrégale alineación', [
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_CHANGES, ['order_id' => $order->id, 'changes' => [['op' => 'add_item', 'description' => 'Alineación']]]),
        ScriptedAIProvider::text('ok'),
    ]);
    $changes = e2Results($provider)[0]['data'];

    expect($changes)->toMatchArray(['status' => 'preview_queued', 'refs' => ['work_order_id' => $order->id]])
        ->and($changes['next_steps'][0])->toBe('Pulsar «Guardar cambios» para guardarlos');

    // Finalizar: refs.work_order_id y los botones reales.
    $provider = e2Agent('finaliza la orden', [
        ScriptedAIProvider::tool(WorkshopTools::FINALIZE_WORK_ORDER, ['order_id' => $order->id]),
        ScriptedAIProvider::text('ok'),
    ]);
    expect(e2Results($provider)[0]['data'])->toMatchArray(['status' => 'confirmation_sent', 'refs' => ['work_order_id' => $order->id], 'order_id' => $order->id])
        ->and(e2Results($provider)[0]['data']['next_steps'])->toBe(['Pulsar «Finalizar» para finalizar la orden', 'Pulsar «Seguir editando» para dejarla abierta']);

    // Cliente: mensaje con «Orden #Y (placa)» y los pasos de la orden.
    $provider = e2Agent('el teléfono es ' . E2_CUSTOMER, [
        ScriptedAIProvider::tool(WorkshopTools::SET_CUSTOMER, ['order_id' => $order->id, 'customer_phone' => E2_CUSTOMER]),
        ScriptedAIProvider::text('ok'),
    ]);
    $customer = e2Results($provider)[0]['data'];

    expect($customer)->toMatchArray(['status' => 'customer_updated', 'refs' => ['work_order_id' => $order->id]])
        ->and($customer['message'])->toContain("Orden #{$order->id} (HSZ039)")->toContain('El informe NO se envió')
        ->and($customer['next_steps'])->toBe($customer['order']['next_steps'])->toContain('Declarar si el cliente autorizó recibir el informe');
});

it('H-13: una propuesta incompleta devuelve qué falta y el siguiente paso; sin campos vacíos de más', function () {
    $provider = e2Agent('frenos', [
        ScriptedAIProvider::tool(WorkshopTools::PROPOSE_WORK_ORDER, ['vehicle_count' => 1, 'services' => [['description' => 'Frenos']]]),
        ScriptedAIProvider::text('¿Cuál es la placa?'),
    ]);
    $draft = WorkOrderDraft::sole();
    $result = e2Results($provider)[0]['data'];

    expect($result)->toMatchArray(['status' => 'incomplete', 'refs' => ['draft_id' => $draft->id]])
        ->and($result['message'])->toBe("A la Propuesta #{$draft->id} le falta: placa. No se registró nada.")
        ->and($result['next_steps'])->toBe(['Enviar: placa', 'Pulsar «Cancelar» si es otra orden'])
        ->and($result['refs'])->not->toHaveKey('work_order_id');
});

// ── E4: instrucciones ────────────────────────────────────────────────────

it('E4: las instrucciones del taller no citan mensajes obsoletos, explican agent_note y errores, y no duplican reglas', function () {
    app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'HSZ039'])->draft;
    app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'ABC123'])->draft;

    $tools = new WorkshopTools($this->mechanic, null, app(WorkOrderService::class), app(\App\Services\Workshop\WorkOrderReportService::class),
        app(\App\Services\Workshop\WorkshopQueryService::class), app(WorkOrderDraftService::class), app(\App\Services\Workshop\WorkshopButtonHandler::class));
    $text = $tools->instructions();
    $photos = \Illuminate\Support\Str::between($text, '### FOTOGRAFÍAS', '### RESPUESTAS DEL SISTEMA');

    expect($text)->not->toContain('ya fue aprobada, cancelada o venció')
        ->toContain('agent_note es una indicación para ti')
        ->toContain('explica error.message y no digas que se hizo')
        ->toContain('details.new_order_offer')
        ->toContain('si falta el teléfono del cliente, puede acompañarlo su nombre')
        ->and(substr_count($text, 'no agregues otra confirmación'))->toBe(0)
        ->and(substr_count($text, 'Una orden finalizada no admite fotos nuevas'))->toBe(1)
        ->and($photos)->toContain('Una orden finalizada no admite fotos nuevas')->toContain('ni afirmes que una foto quedó asociada, retirada o enviada')
        // Con varias propuestas: el estado lo marca, sin repetir la regla general.
        ->and($text)->toContain("Ninguna está EN FOCO.")->not->toContain('Ninguna está EN FOCO: un mensaje');
});
