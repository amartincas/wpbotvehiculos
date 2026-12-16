<?php

/*
 * Etapa 3 — edición conversacional de órdenes ABIERTAS por WhatsApp.
 *
 * La IA (falseada con ScriptedAIProvider) solo prepara la propuesta con
 * propose_work_order_changes; el backend envía la vista previa completa y
 * guarda únicamente con «Guardar cambios» (wou:y), volviendo a validar
 * gestor, taller, estado, revisión y huellas. Meta está falseado (Http::fake).
 */

use App\Jobs\ProcessWhatsAppMessage;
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
use App\Services\Workshop\WorkOrderAmendmentService;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderException;
use App\Services\Workshop\WorkOrderReportService;
use App\Services\Workshop\WorkOrderService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScriptedAIProvider;

const AM_MECHANIC = '573101111111';
const AM_MECHANIC_2 = '573103333333';
const AM_OTHER_STORE = '573102222222';
const AM_CUSTOMER = '573001112233';

beforeEach(function () {
    config(['ai.agent.primary.api_key' => 'sk-test']);
    Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.am.' . uniqid('', true)]]])]);
    approvedReportTemplate();

    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller Uno']);
    $this->otherStore = Store::factory()->subscribed()->create(['name' => 'Taller Dos']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => AM_MECHANIC, 'name' => 'Luis']);
    $this->mechanic2 = StoreManager::create(['store_id' => $this->store->id, 'phone' => AM_MECHANIC_2, 'name' => 'Ana']);
    $this->foreign = StoreManager::create(['store_id' => $this->otherStore->id, 'phone' => AM_OTHER_STORE, 'name' => 'Otro']);
    $this->actor = WorkOrderActor::whatsapp($this->mechanic);
    $this->orders = app(WorkOrderService::class);
    $this->amendments = app(WorkOrderAmendmentService::class);
});

/** Orden ABIERTA de ABC123 con dos trabajos y observaciones. */
function amOrder(array $overrides = [], ?WorkOrderActor $actor = null): WorkOrder
{
    return test()->orders->register($actor ?? test()->actor, [
        'plate' => 'ABC123',
        'customer_phone' => AM_CUSTOMER,
        'mileage' => 40000,
        'services' => [['description' => 'Cambio de aceite', 'cost' => 80000], ['description' => 'Alineación', 'cost' => 40000]],
        'notes' => 'Ruido en la suspensión delantera.',
        ...$overrides,
    ])->order;
}

/** El mecánico escribe; la IA llama UNA tool y responde «ok». Devuelve el resultado de la tool. */
function amTool(string $phone, array $args, string $tool = WorkshopTools::PROPOSE_CHANGES): array
{
    $provider = new ScriptedAIProvider('openai', ScriptedAIProvider::tool($tool, $args), ScriptedAIProvider::text('ok'));
    app()->instance(AIProviderInterface::class, $provider);
    app()->call([new ProcessWhatsAppMessage($phone, 'mensaje', 'wamid.' . uniqid('', true)), 'handle']);

    $result = collect(end($provider->calls)['messages'])->where('role', 'tool')->map(fn ($m) => json_decode($m['content'], true))->values()->all()[0];

    // Plano para las aserciones: datos si ok; si no, error => código.
    return $result['ok'] ? $result['data'] : ['error' => $result['error']['code'], 'message' => $result['error']['message'] ?? null];
}

function amPress(string $phone, string $replyId): void
{
    app()->call([new ProcessWhatsAppMessage($phone, null, 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

/** Textos (texto, cuerpo de botones o de lista) enviados a $phone, en orden. */
function amTexts(string $phone): array
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === $phone)
        ->map(fn ($p) => $p[0]->data())
        ->map(fn ($d) => $d['text']['body'] ?? $d['interactive']['body']['text'] ?? '')
        ->values()->all();
}

function amAllText(string $phone): string
{
    return implode("\n---\n", amTexts($phone));
}

/** Ids de los botones o filas del último mensaje interactivo enviado a $phone. */
function amOptions(string $phone): array
{
    $interactive = Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === $phone && ($r->data()['type'] ?? null) === 'interactive')
        ->map(fn ($p) => $p[0]->data())->last()['interactive'] ?? [];

    return ($interactive['type'] ?? null) === 'list'
        ? array_column($interactive['action']['sections'][0]['rows'], 'id')
        : array_column(array_column($interactive['action']['buttons'] ?? [], 'reply'), 'id');
}

function amButton(string $phone, string $action): string
{
    return collect(amOptions($phone))->first(fn ($id) => str_starts_with($id, "wou:{$action}:"))
        ?? throw new RuntimeException("No hay botón wou:{$action} para {$phone}: " . json_encode(amOptions($phone)));
}

function amSnapshot(WorkOrder $order): array
{
    $order = $order->fresh(['items']);

    return [
        'revision' => $order->revision,
        'items' => $order->items->map(fn ($i) => [$i->position, $i->description, $i->cost])->all(),
        'mileage' => $order->mileage,
        'notes' => $order->notes,
        'next' => [$order->next_service_date?->format('Y-m-d'), $order->next_service_mileage],
    ];
}

// ── Agregar, editar y eliminar trabajos ──────────────────────────────────

it('agrega trabajos: la IA solo propone, la vista previa muestra la orden completa y nada se guarda hasta «Guardar cambios»', function () {
    $order = amOrder();
    $before = amSnapshot($order);

    $result = amTool(AM_MECHANIC, ['plate' => 'abc-123', 'changes' => [['op' => 'add_item', 'description' => 'Filtro de aire', 'cost' => 35000]]]);

    expect($result['status'])->toBe('preview_queued')
        ->and(amSnapshot($order))->toBe($before)
        ->and(WorkOrderRevision::count())->toBe(0);

    $preview = amAllText(AM_MECHANIC);
    expect($preview)
        ->toContain("Cambios propuestos a la orden #{$order->id}")
        ->toContain('1. Cambio de aceite: $80.000')
        ->toContain('2. Alineación: $40.000')
        ->toContain('3. Filtro de aire: $35.000 ➕ nuevo')
        ->toContain('Total: $155.000')
        ->toContain('Cliente: — / ' . AM_CUSTOMER . ' (no cambia)')
        ->toContain('Observaciones: Ruido en la suspensión delantera.')
        ->toContain('¿Guardar estos cambios');

    $draft = WorkOrderDraft::amendments()->sole();
    expect(amOptions(AM_MECHANIC))->toBe(["wou:y:{$draft->id}:1", "wou:e:{$draft->id}:1", "wou:n:{$draft->id}:1"]);

    amPress(AM_MECHANIC, amButton(AM_MECHANIC, 'y'));

    $order->refresh();
    expect($order->items->map->only(['position', 'description', 'cost'])->all())->toBe([
        ['position' => 1, 'description' => 'Cambio de aceite', 'cost' => '80000.00'],
        ['position' => 2, 'description' => 'Alineación', 'cost' => '40000.00'],
        ['position' => 3, 'description' => 'Filtro de aire', 'cost' => '35000.00'],
    ])
        ->and($order->revision)->toBe(1)
        ->and($order->status)->toBe(WorkOrder::STATUS_OPEN)
        ->and(WorkOrderRevision::sole()->only(['revision', 'channel', 'changed_by_store_manager_id']))->toBe(['revision' => 1, 'channel' => 'whatsapp', 'changed_by_store_manager_id' => $this->mechanic->id])
        ->and($draft->fresh()->status)->toBe(WorkOrderDraft::APPROVED);

    // Consulta del contenido actualizado, generado por el backend.
    expect(amAllText(AM_MECHANIC))->toContain("✅ Cambios guardados en la orden #{$order->id} (revisión 1)")
        ->toContain("Orden #{$order->id} (ABC123) · Abierta · revisión 1")
        ->toContain('3. Filtro de aire: $35.000');
});

it('edita y elimina trabajos por posición de la versión mostrada; la vista previa marca lo anterior', function () {
    $order = amOrder();

    // Posiciones de la versión actual: eliminar el 1 y editar el 2 en el mismo lote.
    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [
        ['op' => 'remove_item', 'position' => 1],
        ['op' => 'edit_item', 'position' => 2, 'description' => 'Alineación y balanceo', 'cost' => 55000],
    ]]);

    expect(amAllText(AM_MECHANIC))
        ->toContain('1. Alineación y balanceo: $55.000 ✏️ (antes: Alineación: $40.000)')
        ->toContain('🗑️ Se elimina: Cambio de aceite: $80.000')
        ->toContain('Total: $55.000');

    amPress(AM_MECHANIC, amButton(AM_MECHANIC, 'y'));

    expect(amSnapshot($order)['items'])->toBe([[1, 'Alineación y balanceo', '55000.00']])
        ->and(WorkOrderRevision::sole()->changes['services'])->toEqual([
            'from' => [['description' => 'Cambio de aceite', 'cost' => 80000.0], ['description' => 'Alineación', 'cost' => 40000.0]],
            'to' => [['description' => 'Alineación y balanceo', 'cost' => 55000.0]],
        ]);
});

it('una posición inexistente se rechaza sin crear propuesta', function () {
    $order = amOrder();

    $result = amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'edit_item', 'position' => 7, 'cost' => 1]]]);

    expect($result['error'] ?? null)->toBe('invalid_operation')
        ->and(WorkOrderDraft::amendments()->count())->toBe(0)
        ->and(amSnapshot($order)['revision'])->toBe(0);
});

// ── Kilometraje, observaciones y próximo mantenimiento ───────────────────

it('modifica kilometraje, observaciones (texto exacto) y próximo mantenimiento en una sola propuesta', function () {
    $order = amOrder();
    $notes = "Cliente reporta vibración a 80 km/h.\n  Revisar   rótulas en la próxima visita.";

    amTool(AM_MECHANIC, ['plate' => 'ABC123', 'changes' => [
        ['op' => 'set_mileage', 'mileage' => 45210],
        ['op' => 'set_notes', 'notes' => $notes],
        ['op' => 'set_next_service', 'date' => now()->addMonths(3)->toDateString(), 'mileage' => 50000],
    ]]);

    expect(amAllText(AM_MECHANIC))
        ->toContain('Kilometraje: 45.210 km ✏️ (antes: 40.000 km)')
        ->toContain("Observaciones ✏️ — texto completo que quedará guardado:\n«{$notes}»\nReemplaza a:\n«Ruido en la suspensión delantera.»")
        ->toContain('Próximo mantenimiento: ' . now()->addMonths(3)->toDateString() . ' o 50.000 km ✏️ (antes: —)');

    amPress(AM_MECHANIC, amButton(AM_MECHANIC, 'y'));

    expect(amSnapshot($order))->toMatchArray(['revision' => 1, 'mileage' => 45210, 'notes' => $notes, 'next' => [now()->addMonths(3)->toDateString(), 50000]])
        ->and(array_keys(WorkOrderRevision::sole()->changes))->toEqualCanonicalizing(['mileage', 'notes', 'next_service_date', 'next_service_mileage']);
});

it('append_notes agrega el texto exacto al final sin que la IA reescriba las observaciones anteriores', function () {
    $order = amOrder();

    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'append_notes', 'notes' => 'Se cambió el buje izquierdo.']]]);
    amPress(AM_MECHANIC, amButton(AM_MECHANIC, 'y'));

    expect($order->fresh()->notes)->toBe("Ruido en la suspensión delantera.\nSe cambió el buje izquierdo.");
});

it('al confirmar se guarda el texto de la propuesta, no uno nuevo de la IA', function () {
    $order = amOrder();

    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'set_notes', 'notes' => 'Texto A']]]);
    $draft = WorkOrderDraft::amendments()->sole();

    // Lo guardado es exactamente data.result (la vista previa); la IA no interviene al pulsar.
    expect($draft->data['result']['notes'])->toBe('Texto A');
    amPress(AM_MECHANIC, amButton(AM_MECHANIC, 'y'));

    expect($order->fresh()->notes)->toBe('Texto A');
});

it('cambios que no modifican nada, placa o teléfono se rechazan', function (array $changes, string $code) {
    $order = amOrder();

    $result = amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => $changes]);

    expect($result['error'] ?? null)->toBe($code)
        ->and(WorkOrderDraft::amendments()->count())->toBe(0)
        ->and($order->fresh()->vehicle->plate)->toBe('ABC123')
        ->and($order->fresh()->customer_phone)->toBe(AM_CUSTOMER);
})->with([
    'sin cambios reales' => [[['op' => 'set_mileage', 'mileage' => 40000]], 'no_changes'],
    'placa' => [[['op' => 'set_plate', 'plate' => 'XYZ987']], 'invalid_operation'],
    'teléfono' => [[['op' => 'set_customer_phone', 'customer_phone' => '573009998877']], 'invalid_operation'],
    'lista vacía' => [[], 'invalid_operation'],
    'kilometraje inválido' => [[['op' => 'set_mileage', 'mileage' => -5]], 'invalid_data'],
]);

it('amend no acepta placa ni teléfono aunque se llame directo al servicio', function () {
    $order = amOrder();

    foreach ([['op' => 'set_plate', 'plate' => 'XYZ987'], ['op' => 'set_customer', 'customer_phone' => '573009998877'], ['op' => 'add_item', 'description' => 'x', 'plate' => 'XYZ987', 'customer_phone' => '573009998877']] as $op) {
        try {
            $this->orders->amend($order, $this->actor, $order->fresh()->revision, [$op]);
        } catch (WorkOrderException) {
        }
    }

    expect($order->fresh()->vehicle->plate)->toBe('ABC123')
        ->and($order->fresh()->customer_phone)->toBe(AM_CUSTOMER);
});

// ── Vista previa, corrección y cancelación ───────────────────────────────

it('«Descartar» no cambia la orden y el botón «Guardar» de esa propuesta ya no sirve', function () {
    $order = amOrder();
    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'set_mileage', 'mileage' => 99999]]]);
    $save = amButton(AM_MECHANIC, 'y');

    amPress(AM_MECHANIC, amButton(AM_MECHANIC, 'n'));
    amPress(AM_MECHANIC, $save);

    expect(amSnapshot($order)['revision'])->toBe(0)
        ->and(WorkOrderDraft::amendments()->sole()->status)->toBe(WorkOrderDraft::REJECTED)
        ->and(amAllText(AM_MECHANIC))->toContain("Cambios descartados. La orden #{$order->id} no cambió.")
        ->toContain('ya se guardó, se descartó o venció');
});

it('«Corregir» reemplaza la propuesta por una versión nueva; el botón de la versión anterior se rechaza sin invalidar la nueva', function () {
    $order = amOrder();
    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'add_item', 'description' => 'Frenos', 'cost' => 10000]]]);
    $oldSave = amButton(AM_MECHANIC, 'y');

    amPress(AM_MECHANIC, amButton(AM_MECHANIC, 'e'));
    expect(WorkOrderDraft::amendments()->sole()->status)->toBe(WorkOrderDraft::CORRECTING)
        ->and(amAllText(AM_MECHANIC))->toContain("Escribe cómo deben quedar los cambios de la orden #{$order->id}");

    // La IA ve la propuesta en corrección y envía los cambios definitivos (sin volver a elegir orden).
    $state = app(WorkshopTools::class, ['manager' => $this->mechanic, 'messageId' => null])->instructions();
    expect($state)->toContain('el mecánico pulsó «Corregir»')->toContain('"description":"Frenos"');

    $result = amTool(AM_MECHANIC, ['changes' => [['op' => 'add_item', 'description' => 'Pastillas de freno', 'cost' => 120000]]]);
    expect($result['version'])->toBe(2)
        ->and(WorkOrderDraft::amendments()->count())->toBe(1);

    amPress(AM_MECHANIC, $oldSave);
    expect(amSnapshot($order)['revision'])->toBe(0)
        ->and(WorkOrderDraft::amendments()->sole()->status)->toBe(WorkOrderDraft::PROPOSED)
        ->and(amAllText(AM_MECHANIC))->toContain('Esa vista previa ya no es la vigente');

    amPress(AM_MECHANIC, amButton(AM_MECHANIC, 'y'));
    expect(amSnapshot($order)['items'][2])->toBe([3, 'Pastillas de freno', '120000.00']);
});

it('guardar es de un solo uso: una segunda pulsación no vuelve a aplicar los cambios', function () {
    $order = amOrder();
    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'add_item', 'description' => 'Frenos']]]);
    $save = amButton(AM_MECHANIC, 'y');

    amPress(AM_MECHANIC, $save);
    amPress(AM_MECHANIC, $save);

    expect(amSnapshot($order)['revision'])->toBe(1)
        ->and(count(amSnapshot($order)['items']))->toBe(3)
        ->and(amAllText(AM_MECHANIC))->toContain('Esos cambios ya se guardaron');
});

it('la vista previa vence a los 30 minutos', function () {
    $order = amOrder();
    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'add_item', 'description' => 'Frenos']]]);

    $this->travel(WorkOrderDraft::AMEND_TTL_MINUTES + 1)->minutes();
    amPress(AM_MECHANIC, amButton(AM_MECHANIC, 'y'));

    expect(amSnapshot($order)['revision'])->toBe(0)
        ->and(amAllText(AM_MECHANIC))->toContain('venció');
});

// ── Propuestas desactualizadas y concurrencia (secuencial) ───────────────

it('una propuesta desactualizada se rechaza, no guarda nada, queda inválida y muestra la orden vigente', function () {
    $order = amOrder();

    // Luis y Ana preparan cambios sobre la revisión 0; Ana guarda primero.
    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'edit_item', 'position' => 2, 'cost' => 45000]]]);
    $luisSave = amButton(AM_MECHANIC, 'y');
    amTool(AM_MECHANIC_2, ['order_id' => $order->id, 'changes' => [['op' => 'remove_item', 'position' => 1]]]);
    amPress(AM_MECHANIC_2, amButton(AM_MECHANIC_2, 'y'));

    $afterAna = amSnapshot($order);
    amPress(AM_MECHANIC, $luisSave);

    $luisDraft = WorkOrderDraft::amendments()->where('store_manager_id', $this->mechanic->id)->sole();
    expect(amSnapshot($order))->toBe($afterAna)
        ->and($afterAna['revision'])->toBe(1)
        ->and($luisDraft->status)->toBe(WorkOrderDraft::STALE)
        ->and(amAllText(AM_MECHANIC))->toContain("La orden #{$order->id} cambió desde que se mostró")
        ->toContain('No se guardó nada')
        ->toContain("Orden #{$order->id} (ABC123) · Abierta · revisión 1");

    // Volver a pulsar sigue sin guardar.
    amPress(AM_MECHANIC, $luisSave);
    expect(amSnapshot($order))->toBe($afterAna)
        ->and(amAllText(AM_MECHANIC))->toContain('quedó desactualizada');
});

it('la huella detecta un trabajo distinto aunque la revisión coincida (defensa adicional)', function () {
    $order = amOrder();
    $real = WorkOrderService::itemFingerprint($this->orders->currentData($order)['services'][0]);

    expect(fn () => $this->orders->amend($order, $this->actor, 0, [['op' => 'remove_item', 'position' => 1, 'expected' => strrev($real)]]))
        ->toThrow(fn (WorkOrderException $e) => expect($e->errorCode)->toBe('stale_version'))
        ->and(fn () => $this->orders->amend($order, $this->actor, 0, [['op' => 'set_notes', 'notes' => 'x', 'expected' => WorkOrderService::notesFingerprint('otra cosa')]]))
        ->toThrow(fn (WorkOrderException $e) => expect($e->errorCode)->toBe('stale_version'))
        ->and(fn () => $this->orders->amend($order, $this->actor, 0, [['op' => 'remove_item', 'position' => 1]]))
        ->toThrow(fn (WorkOrderException $e) => expect($e->errorCode)->toBe('stale_version'));
    expect(amSnapshot($order)['revision'])->toBe(0);
});

// ── Órdenes finalizadas y permisos ───────────────────────────────────────

it('una orden finalizada no admite propuestas, y una propuesta previa a la finalización ya no se guarda', function () {
    $order = amOrder();
    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'add_item', 'description' => 'Frenos']]]);
    $save = amButton(AM_MECHANIC, 'y');

    finalizeOrder($order);
    $finalized = amSnapshot($order);

    amPress(AM_MECHANIC, $save);
    expect(amSnapshot($order))->toBe($finalized)
        ->and(WorkOrderDraft::amendments()->sole()->status)->toBe(WorkOrderDraft::STALE)
        ->and(amAllText(AM_MECHANIC))->toContain('está finalizada: no admite cambios');

    $byId = amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'add_item', 'description' => 'Frenos']]]);
    $byPlate = amTool(AM_MECHANIC, ['plate' => 'ABC123', 'changes' => [['op' => 'add_item', 'description' => 'Frenos']]]);

    expect($byId['error'])->toBe('order_finalized')
        ->and($byPlate['error'])->toBe('no_open_order')
        ->and(amSnapshot($order))->toBe($finalized);
});

it('un gestor de otro taller no ve ni modifica la orden; otro gestor del taller no decide propuestas ajenas', function () {
    $order = amOrder();

    $foreign = amTool(AM_OTHER_STORE, ['order_id' => $order->id, 'changes' => [['op' => 'add_item', 'description' => 'x']]]);
    expect($foreign['error'])->toBe('not_found');

    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'add_item', 'description' => 'Frenos']]]);
    $save = amButton(AM_MECHANIC, 'y');

    amPress(AM_OTHER_STORE, $save);
    amPress(AM_MECHANIC_2, $save);
    amPress(AM_MECHANIC_2, str_replace('wou:y:', 'wou:n:', $save));

    expect(amSnapshot($order)['revision'])->toBe(0)
        ->and(WorkOrderDraft::amendments()->sole()->status)->toBe(WorkOrderDraft::PROPOSED)
        ->and(amTexts(AM_OTHER_STORE))->toContain('Esa opción ya no está disponible para tu número.')
        ->and(amTexts(AM_MECHANIC_2))->toContain('Esa opción ya no está disponible para tu número.');
});

it('un gestor desactivado ya no puede guardar su propuesta', function () {
    $order = amOrder();
    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'add_item', 'description' => 'Frenos']]]);
    $save = amButton(AM_MECHANIC, 'y');

    $this->mechanic->update(['is_active' => false]);
    amPress(AM_MECHANIC, $save);

    expect(amSnapshot($order)['revision'])->toBe(0);
});

it('otro gestor autorizado del mismo taller puede proponer y guardar cambios en la orden que abrió un compañero', function () {
    $order = amOrder();

    amTool(AM_MECHANIC_2, ['plate' => 'ABC123', 'changes' => [['op' => 'add_item', 'description' => 'Frenos']]]);
    amPress(AM_MECHANIC_2, amButton(AM_MECHANIC_2, 'y'));

    expect(amSnapshot($order)['revision'])->toBe(1)
        ->and(WorkOrderRevision::sole()->changed_by_store_manager_id)->toBe($this->mechanic2->id)
        ->and($order->fresh()->created_by_store_manager_id)->toBe($this->mechanic->id);
});

// ── Varias órdenes abiertas de la placa ──────────────────────────────────

it('con varias órdenes abiertas de la placa nunca elige: envía la lista aunque la IA indique un número', function () {
    $a = amOrder();
    $b = amOrder(['services' => [['description' => 'Frenos']]], WorkOrderActor::whatsapp($this->mechanic2)->withReference('ref-b'));

    $byPlate = amTool(AM_MECHANIC, ['plate' => 'ABC123', 'changes' => [['op' => 'add_item', 'description' => 'Lavado']]]);
    $draft = WorkOrderDraft::amendments()->sole();

    expect($byPlate['status'])->toBe('choice_sent')
        ->and($draft->status)->toBe(WorkOrderDraft::COLLECTING)
        ->and($draft->work_order_id)->toBeNull()
        ->and(amOptions(AM_MECHANIC))->toBe(["wou:s:{$draft->id}:1:{$a->id}", "wou:s:{$draft->id}:1:{$b->id}"]);

    $byId = amTool(AM_MECHANIC, ['order_id' => $b->id, 'changes' => [['op' => 'add_item', 'description' => 'Lavado']]]);
    expect($byId['status'])->toBe('choice_sent');

    // Elegir B: vista previa de B; guardar solo cambia B.
    $latest = WorkOrderDraft::amendments()->latest('id')->first();
    amPress(AM_MECHANIC, "wou:s:{$latest->id}:1:{$b->id}");

    expect(amAllText(AM_MECHANIC))->toContain("Cambios propuestos a la orden #{$b->id}");
    amPress(AM_MECHANIC, amButton(AM_MECHANIC, 'y'));

    expect(amSnapshot($b)['items'])->toBe([[1, 'Frenos', null], [2, 'Lavado', null]])
        ->and(amSnapshot($a)['revision'])->toBe(0);
});

it('una fila manipulada con una orden de otra placa u otro taller no se acepta', function () {
    amOrder();
    amOrder([], WorkOrderActor::whatsapp($this->mechanic2)->withReference('ref-b'));
    $otherPlate = amOrder(['plate' => 'XYZ987'], $this->actor->withReference('ref-c'));
    $foreignOrder = amOrder([], WorkOrderActor::whatsapp($this->foreign)->withReference('ref-d'));

    amTool(AM_MECHANIC, ['plate' => 'ABC123', 'changes' => [['op' => 'add_item', 'description' => 'Lavado']]]);
    $draft = WorkOrderDraft::amendments()->sole();

    amPress(AM_MECHANIC, "wou:s:{$draft->id}:1:{$otherPlate->id}");
    amPress(AM_MECHANIC, "wou:s:{$draft->id}:1:{$foreignOrder->id}");

    expect($draft->fresh()->status)->toBe(WorkOrderDraft::COLLECTING)
        ->and($draft->fresh()->work_order_id)->toBeNull()
        ->and(WorkOrderRevision::count())->toBe(0);
});

// ── Aislamiento respecto de las propuestas de apertura ───────────────────

it('las propuestas de cambios no se mezclan con las de apertura (foco, lista ni botones wod)', function () {
    $order = amOrder();
    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'add_item', 'description' => 'Frenos']]]);
    $amendment = WorkOrderDraft::amendments()->sole();

    $drafts = app(WorkOrderDraftService::class);
    expect($drafts->activeListFor($this->actor))->toHaveCount(0)
        ->and($drafts->focusFor($this->actor))->toBeNull();

    amPress(AM_MECHANIC, "wod:ok:{$amendment->id}:{$amendment->version}");

    expect(WorkOrder::count())->toBe(1)
        ->and($amendment->fresh()->status)->toBe(WorkOrderDraft::PROPOSED);
});

// ── Integración con apertura, finalización e informes ────────────────────

it('flujo completo: abrir sin trabajos, agregarlos por WhatsApp, finalizar y recién entonces enviar el informe', function () {
    $draft = app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'ABC123', 'customer_phone' => AM_CUSTOMER])->draft;
    amPress(AM_MECHANIC, "wod:ok:{$draft->id}:{$draft->version}");
    $order = WorkOrder::sole();
    $this->orders->declareReportAuthorization($order, $this->actor, ReportAuthorizationEvidence::panelAction('t'));

    // Sin trabajos no se puede finalizar.
    expect(amTool(AM_MECHANIC, ['order_id' => $order->id], WorkshopTools::FINALIZE_WORK_ORDER)['error'])->toBe('no_items');

    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'add_item', 'description' => 'Cambio de aceite', 'cost' => 80000], ['op' => 'set_mileage', 'mileage' => 51000]]]);
    amPress(AM_MECHANIC, amButton(AM_MECHANIC, 'y'));

    // Abierta: el informe sigue bloqueado aunque haya cambios guardados.
    $order->refresh();
    expect(app(WorkOrderReportService::class)->request($order, $this->actor, WorkOrderReportService::MODE_SEND, 'k1')->code)->toBe(ReportRequestResult::ORDER_OPEN)
        ->and($order->report_authorization_id)->not->toBeNull(); // amend conserva la declaración

    amTool(AM_MECHANIC, ['order_id' => $order->id], WorkshopTools::FINALIZE_WORK_ORDER);
    $finalize = collect(amOptions(AM_MECHANIC))->first(fn ($id) => str_starts_with($id, 'wof:y:'));
    expect($finalize)->toBe("wof:y:{$order->id}:1");
    amPress(AM_MECHANIC, $finalize);

    $order->refresh();
    expect($order->status)->toBe(WorkOrder::STATUS_FINALIZED)->and($order->revision)->toBe(2);

    $result = app(WorkOrderReportService::class)->request($order, $this->actor, WorkOrderReportService::MODE_SEND, 'k2');
    expect($result->code)->toBe(ReportRequestResult::QUEUED)
        ->and(WorkOrderReportDelivery::sole()->order_revision)->toBe(2)
        ->and(WorkOrderReportDelivery::sole()->report_text)->toContain('Cambio de aceite');
});

it('regresión etapa 1: un cambio guardado deja el informe de la revisión nueva pendiente y la entrega anterior como historial', function () {
    $order = amOrder();
    $this->orders->declareReportAuthorization($order, $this->actor, ReportAuthorizationEvidence::panelAction('t'));

    // Una entrega previa (p. ej. de una revisión anterior) no se toca al cambiar la orden.
    $old = WorkOrderReportDelivery::create([
        'work_order_id' => $order->id, 'store_id' => $order->store_id, 'recipient_phone' => AM_CUSTOMER,
        'order_revision' => 0, 'status' => WorkOrderReportDelivery::SENT, 'kind' => WorkOrderReportDelivery::KIND_FIRST, 'channel' => WorkOrderReportDelivery::CHANNEL_TEXT, 'requested_via' => 'whatsapp',
    ]);

    amTool(AM_MECHANIC, ['order_id' => $order->id, 'changes' => [['op' => 'add_item', 'description' => 'Frenos']]]);
    amPress(AM_MECHANIC, amButton(AM_MECHANIC, 'y'));

    $order->refresh();
    expect($order->revision)->toBe(1)
        ->and($order->report_status)->toBe(WorkOrder::REPORT_PENDING)
        ->and($old->fresh()->status)->toBe(WorkOrderReportDelivery::SENT)
        ->and(WorkOrderReportDelivery::count())->toBe(1);
});
