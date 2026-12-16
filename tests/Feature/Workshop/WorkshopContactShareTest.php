<?php

/*
 * Teléfono del cliente desde un contacto compartido por WhatsApp (tipo
 * `contacts`): extracción y validación de teléfonos, selección con botones
 * sin IA, asignación con las operaciones existentes (revise / updateCustomer)
 * y rechazo de selecciones manipuladas o ajenas.
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;
use App\Services\Workshop\ReportAuthorizationEvidence;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderService;
use App\Services\Workshop\WorkshopContactHandler;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const CS_MECHANIC = '573105550001';
const CS_MECHANIC_B = '573105550002';

beforeEach(function () {
    Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.out.' . uniqid('', true)]]])]);

    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller A']);
    $this->storeB = Store::factory()->subscribed()->create(['name' => 'Taller B']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => CS_MECHANIC, 'name' => 'Mecánico A']);
    $this->mechanicB = StoreManager::create(['store_id' => $this->storeB->id, 'phone' => CS_MECHANIC_B, 'name' => 'Mecánico B']);
});

/** Contacto como lo envía Meta en message.contacts[]. */
function csContact(?string $name, array $phones): array
{
    return [
        'name' => $name ? ['formatted_name' => $name, 'first_name' => explode(' ', $name)[0]] : [],
        'phones' => array_map(fn ($p) => is_array($p) ? $p : ['phone' => $p, 'type' => 'CELL'], $phones),
        'emails' => [['email' => 'no-se-usa@example.com']],
    ];
}

function csShare(string $from, array $contacts, ?string $wamid = null): void
{
    app()->call([new ProcessWhatsAppMessage($from, null, $wamid ?? 'wamid.' . uniqid('', true), 'contacts', null, null, null, WorkshopContactHandler::sanitize($contacts)), 'handle']);
}

function csPress(string $from, string $replyId, string $title = 'opción'): void
{
    app()->call([new ProcessWhatsAppMessage($from, $title, 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

function csSent(string $to): \Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === $to)->map(fn ($p) => $p[0]->data())->values();
}

/** Ids de la última lista o botonera enviada al teléfono. */
function csOptions(string $to): array
{
    $last = csSent($to)->last(fn ($m) => ($m['type'] ?? null) === 'interactive');
    $action = $last['interactive']['action'] ?? [];

    return isset($action['sections'])
        ? array_column($action['sections'][0]['rows'], 'id')
        : array_map(fn ($b) => $b['reply']['id'], $action['buttons'] ?? []);
}

function csLastBody(string $to): string
{
    $last = csSent($to)->last();

    return $last['text']['body'] ?? $last['interactive']['body']['text'] ?? '';
}

function csOption(string $to, string $needle): string
{
    return collect(csOptions($to))->first(fn ($id) => str_contains($id, $needle)) ?? throw new RuntimeException("Opción {$needle} no encontrada");
}

function csOrder(StoreManager $manager, array $extra = [], bool $authorized = false): WorkOrder
{
    $data = ['plate' => 'ABC123', 'services' => [['description' => 'Aceite', 'cost' => 100]]] + $extra;
    $evidence = $authorized ? ReportAuthorizationEvidence::whatsappButton('wamid.auth.' . uniqid(), 'woa:yes') : null;

    return app(WorkOrderService::class)->register(WorkOrderActor::whatsapp($manager), $data, $evidence)->order;
}

it('el webhook encola el contacto con solo nombre y teléfonos (no el resto de la tarjeta)', function () {
    config(['services.whatsapp.app_secret' => TEST_META_APP_SECRET]);
    Queue::fake();

    $message = [
        'from' => CS_MECHANIC, 'id' => 'wamid.contact.1', 'timestamp' => (string) now()->timestamp, 'type' => 'contacts',
        'contacts' => [csContact('Erika Bonilla', [['phone' => '+57 300 784 0549', 'wa_id' => '573007840549', 'type' => 'CELL']])],
    ];

    postMetaWebhook(metaPayload(metaChange(messages: [$message])))->assertOk();

    Queue::assertPushed(ProcessWhatsAppMessage::class, fn (ProcessWhatsAppMessage $job) => $job->messageType === 'contacts'
        && $job->contacts === [['name' => 'Erika Bonilla', 'phones' => [['phone' => '+57 300 784 0549', 'wa_id' => '573007840549']]]]);
});

it('extrae teléfonos válidos, prefiere wa_id, descarta inválidos y repetidos', function () {
    $options = WorkshopContactHandler::options([
        csContact('Erika', [['phone' => '+57 300 784 0549', 'wa_id' => '573007840549'], '123', 'abc']),
        csContact('Erika (otro)', ['+57 (300) 784-0549', '310 222 3344']),
        csContact(null, []),
    ]);

    expect($options)->toBe([
        ['name' => 'Erika', 'phone' => '573007840549'],
        ['name' => 'Erika (otro)', 'phone' => '3102223344'],
    ]);
});

it('un solo número válido: se ofrece y, al elegir la orden, se asigna con nombre y se piden los botones de autorización', function () {
    $order = csOrder($this->mechanic);

    csShare(CS_MECHANIC, [csContact('Erika Bonilla', [['phone' => '+57 300 784 0549', 'wa_id' => '573007840549']])]);

    // Sin paso de teléfono: directamente la lista de órdenes (con Cancelar).
    expect(csLastBody(CS_MECHANIC))->toContain('Erika Bonilla — 573007840549')
        ->and(csOptions(CS_MECHANIC))->toContain(WorkshopContactHandler::PREFIX . 'x:' . explode(':', csOptions(CS_MECHANIC)[0])[2])
        ->and($order->fresh()->customer_phone)->toBeNull();

    csPress(CS_MECHANIC, csOption(CS_MECHANIC, ":o{$order->id}:"));

    $order->refresh();
    expect($order->customer_phone)->toBe('573007840549')
        ->and($order->customer_name)->toBe('Erika Bonilla')
        ->and($order->revision)->toBe(1)
        ->and(csOptions(CS_MECHANIC))->toBe(["woa:yes:{$order->id}:573007840549", "woa:no:{$order->id}:573007840549"]);
});

it('contacto con varios números: se elige uno y solo ese se asigna', function () {
    $order = csOrder($this->mechanic);

    csShare(CS_MECHANIC, [csContact('Luis', ['+57 300 111 2233', '+57 310 444 5566'])]);
    $phoneOptions = csOptions(CS_MECHANIC);

    expect($phoneOptions)->toHaveCount(3) // 2 teléfonos + Cancelar
        ->and(csLastBody(CS_MECHANIC))->toContain('varios teléfonos');

    csPress(CS_MECHANIC, $phoneOptions[1]);
    expect(csLastBody(CS_MECHANIC))->toContain('573104445566');

    csPress(CS_MECHANIC, csOption(CS_MECHANIC, ":o{$order->id}:"));

    expect($order->fresh()->customer_phone)->toBe('573104445566');
});

it('varios contactos: ofrece los teléfonos de todos para elegir uno', function () {
    csOrder($this->mechanic);

    csShare(CS_MECHANIC, [csContact('Ana', ['+57 300 111 2233']), csContact('Juan', ['+57 300 999 8877'])]);

    expect(csOptions(CS_MECHANIC))->toHaveCount(3);
});

it('contacto sin teléfono o con números inválidos: lo dice y permite escribir el número', function (array $contact) {
    $order = csOrder($this->mechanic);

    csShare(CS_MECHANIC, [$contact]);

    expect(csLastBody(CS_MECHANIC))->toContain('no tiene un teléfono válido')
        ->and(csLastBody(CS_MECHANIC))->toContain('escribirme el número')
        ->and(csSent(CS_MECHANIC)->where('type', 'interactive'))->toBeEmpty()
        ->and($order->fresh()->customer_phone)->toBeNull();
})->with([
    'sin teléfonos' => [csContact('Sin número', [])],
    'números inválidos' => [csContact('Mal', ['123', 'abc'])],
]);

it('rechaza selecciones manipuladas, vencidas o de otro remitente sin cambiar nada', function () {
    $order = csOrder($this->mechanic);
    $foreign = csOrder($this->mechanicB);

    csShare(CS_MECHANIC, [csContact('Erika', ['+57 300 784 0549'])]);
    $valid = csOption(CS_MECHANIC, ":o{$order->id}:");
    [, , $token] = explode(':', $valid);

    csPress(CS_MECHANIC_B, $valid);                                        // otro remitente
    csPress(CS_MECHANIC, "woc:t:{$token}:7:o{$order->id}:0");              // índice inexistente
    csPress(CS_MECHANIC, "woc:t:0000000000000000:0:o{$order->id}:0");      // token desconocido
    csPress(CS_MECHANIC, 'woc:t:zzz');                                     // mal formado

    expect(csLastBody(CS_MECHANIC_B))->toContain('ya no está disponible')
        ->and(csLastBody(CS_MECHANIC))->toContain('ya no está disponible')
        ->and($order->fresh()->customer_phone)->toBeNull();

    // Token válido apuntando a una orden de OTRO taller: no la encuentra.
    csPress(CS_MECHANIC, "woc:t:{$token}:0:o{$foreign->id}:0");

    expect(csLastBody(CS_MECHANIC))->toContain('Orden no encontrada')
        ->and($foreign->fresh()->customer_phone)->toBeNull()
        ->and($foreign->fresh()->revision)->toBe(0);
});

it('propuesta en corrección: aparece como destino, se corrige con revise() y se envía la nueva vista previa', function () {
    $drafts = app(WorkOrderDraftService::class);
    $actor = WorkOrderActor::whatsapp($this->mechanic, 'wamid.p1');
    $other = $drafts->propose($actor, ['plate' => 'XYZ987', 'services' => [['description' => 'Frenos']]])->draft;
    $draft = $drafts->propose(WorkOrderActor::whatsapp($this->mechanic, 'wamid.p2'), ['plate' => 'ABC123', 'services' => [['description' => 'Aceite']]])->draft;
    $drafts->startCorrection($draft, 1, $actor);

    csShare(CS_MECHANIC, [csContact('Erika', ['+57 300 784 0549'])]);

    // Solo la propuesta EN FOCO (en corrección); la otra pendiente no.
    expect(collect(csOptions(CS_MECHANIC))->filter(fn ($id) => preg_match('/:d\d+:\d+$/', $id) === 1)->values()->all())
        ->toBe([collect(csOptions(CS_MECHANIC))->first(fn ($id) => str_contains($id, ":d{$draft->id}:1"))]);

    csPress(CS_MECHANIC, csOption(CS_MECHANIC, ":d{$draft->id}:1"));

    $draft->refresh();
    expect($draft->status)->toBe(WorkOrderDraft::PROPOSED)
        ->and($draft->version)->toBe(2)
        ->and($draft->data['customer_phone'])->toBe('573007840549')
        ->and($draft->data['customer_name'])->toBe('Erika')
        ->and(csOptions(CS_MECHANIC))->toContain("wod:ok:{$draft->id}:2")
        ->and($other->fresh()->only(['status', 'version']))->toBe(['status' => WorkOrderDraft::PROPOSED, 'version' => 1])
        ->and(WorkOrder::count())->toBe(0);
});

it('reemplazar el teléfono de una orden autorizada pide confirmación; al confirmar anula la autorización y deja el informe pendiente', function () {
    $order = csOrder($this->mechanic, ['customer_phone' => '573001112233', 'customer_name' => 'Cliente Anterior'], authorized: true);
    expect($order->report_authorization_id)->not->toBeNull();

    csShare(CS_MECHANIC, [csContact('Erika', ['+57 300 784 0549'])]);
    csPress(CS_MECHANIC, csOption(CS_MECHANIC, ":o{$order->id}:"));

    // Aún no cambia: se pide confirmar el reemplazo.
    expect(csLastBody(CS_MECHANIC))->toContain('ya tiene el teléfono 573001112233')
        ->and(csLastBody(CS_MECHANIC))->toContain('autorización del informe se anula')
        ->and($order->fresh()->customer_phone)->toBe('573001112233');

    csPress(CS_MECHANIC, csOption(CS_MECHANIC, 'woc:c:'));

    $order->refresh();
    expect($order->customer_phone)->toBe('573007840549')
        ->and($order->customer_name)->toBe('Erika')
        ->and($order->report_authorization_id)->toBeNull()
        ->and($order->report_status)->toBe(WorkOrder::REPORT_PENDING)
        ->and($order->revision)->toBe(1)
        ->and(app(\App\Services\Workshop\WorkOrderReportService::class)->isAuthorized($order))->toBeFalse()
        ->and(csOptions(CS_MECHANIC))->toBe(["woa:yes:{$order->id}:573007840549", "woa:no:{$order->id}:573007840549"]);
});

it('cancelar el reemplazo no cambia la orden ni su autorización', function () {
    $order = csOrder($this->mechanic, ['customer_phone' => '573001112233'], authorized: true);

    csShare(CS_MECHANIC, [csContact('Erika', ['+57 300 784 0549'])]);
    csPress(CS_MECHANIC, csOption(CS_MECHANIC, ":o{$order->id}:"));
    csPress(CS_MECHANIC, csOption(CS_MECHANIC, 'woc:x:'));

    expect($order->fresh()->only(['customer_phone', 'revision', 'report_authorization_id']))
        ->toBe(['customer_phone' => '573001112233', 'revision' => 0, 'report_authorization_id' => $order->report_authorization_id])
        ->and(csLastBody(CS_MECHANIC))->toContain('no se asignó');
});

it('el mismo teléfono que ya tenía no cambia nada ni anula la autorización', function () {
    $order = csOrder($this->mechanic, ['customer_phone' => '573007840549', 'customer_name' => 'Erika'], authorized: true);

    csShare(CS_MECHANIC, [csContact('Erika', ['+57 300 784 0549'])]);
    csPress(CS_MECHANIC, csOption(CS_MECHANIC, ":o{$order->id}:"));

    expect($order->fresh()->only(['revision', 'report_authorization_id']))->toBe(['revision' => 0, 'report_authorization_id' => $order->report_authorization_id])
        ->and(csLastBody(CS_MECHANIC))->toContain('ya tenía ese cliente');
});

it('la selección se usa una sola vez y se rechaza si la orden cambió desde la lista', function () {
    $order = csOrder($this->mechanic);
    $second = csOrder($this->mechanic, ['plate' => 'XYZ987']);

    csShare(CS_MECHANIC, [csContact('Erika', ['+57 300 784 0549'])]);
    $pick = csOption(CS_MECHANIC, ":o{$order->id}:");
    $stale = csOption(CS_MECHANIC, ":o{$second->id}:");

    csPress(CS_MECHANIC, $pick);
    csPress(CS_MECHANIC, $pick); // doble pulsación

    expect($order->fresh()->revision)->toBe(1)
        ->and(csLastBody(CS_MECHANIC))->toContain('ya no está disponible');

    // Lista nueva; la orden cambia antes de pulsar.
    csShare(CS_MECHANIC, [csContact('Erika', ['+57 300 784 0549'])]);
    $stale = csOption(CS_MECHANIC, ":o{$second->id}:");
    app(WorkOrderService::class)->updateCustomer($second, WorkOrderActor::whatsapp($this->mechanic), ['customer_phone' => '573009998877']);
    csPress(CS_MECHANIC, $stale);

    expect(csLastBody(CS_MECHANIC))->toContain('cambió desde que se mostró la lista')
        ->and($second->fresh()->customer_phone)->toBe('573009998877');
});

it('fuera del contexto de un taller el contacto se ignora como antes', function () {
    csShare('573009990000', [csContact('Erika', ['+57 300 784 0549'])]);

    expect(csSent('573009990000'))->toBeEmpty();
});
