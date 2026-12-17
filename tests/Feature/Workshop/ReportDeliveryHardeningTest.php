<?php

/*
 * Etapa 1 — envío robusto del informe: transiciones de estado, identidad
 * canónica del destinatario, instantánea exacta (bytes y hash), first /
 * retry / resend con idempotencia, compromiso T1/T2, resultados
 * desconocidos, conciliación, webhooks (WAMID y biz_opaque_callback_data),
 * historial de la IA y estado persistido en el panel.
 *
 * Todo con Http::fake: NADA de esto prueba la integración real con Meta.
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Jobs\SendWorkOrderReport;
use App\Livewire\WhatsAppChatCenter;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSession;
use App\Models\WorkOrder;
use App\Models\WorkOrderReportDelivery;
use App\Services\Conversations\ConversationContext;
use App\Services\Identity\ConsentService;
use App\Services\Identity\IdentityService;
use App\Services\WhatsAppStatusTracker;
use App\Services\Workshop\ReportAuthorizationEvidence;
use App\Services\Workshop\ReportRequestResult;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderReportService;
use App\Services\Workshop\WorkOrderService;
use App\Services\Workshop\WorkshopButtonHandler;
use App\Services\Workshop\WorkshopReportHandler;
use App\Support\DeliveryStatus;
use App\Support\Phone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const S1_CUSTOMER = '573001112233';
const S1_MECHANIC = '573101111111';

beforeEach(function () {
    $this->meta = 'ok';
    Http::fake(fn (HttpRequest $request) => match ($this->meta) {
        'ok' => Http::response(['messages' => [['id' => 'wamid.s1.' . uniqid('', true)]]]),
        'reject' => Http::response(['error' => ['message' => 'Recipient not on WhatsApp', 'code' => 131026]], 400),
        'timeout' => throw new ConnectionException('cURL error 28: Operation timed out after 15000 milliseconds'),
        'refused' => throw new ConnectionException('cURL error 7: Failed to connect to graph.facebook.com'),
        'noid' => Http::response(['messages' => []]),
    });

    approvedReportTemplate();
    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller Uno']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => S1_MECHANIC, 'name' => 'Mecánico']);
    $this->actor = WorkOrderActor::whatsapp($this->mechanic);
    $this->orders = app(WorkOrderService::class);
    $this->reports = app(WorkOrderReportService::class);
});

/** Orden abierta y finalizada (el informe solo se envía con la orden finalizada). */
function s1Order(array $overrides = []): WorkOrder
{
    return finalizeOrder(test()->orders->register(test()->actor, [
        'plate' => 'QES443',
        'services' => [['description' => 'Cambio de aceite', 'cost' => 85000]],
        'customer_phone' => S1_CUSTOMER,
        ...$overrides,
    ], ReportAuthorizationEvidence::panelAction('test'))->order);
}

function s1Run(int $deliveryId): void
{
    app()->call([new SendWorkOrderReport($deliveryId), 'handle']);
}

/** Peticiones de informe a Meta (las que llevan el dato de correlación). */
function s1ReportRequests(): array
{
    return Http::recorded(fn (HttpRequest $r) => str_contains($r->body(), '"biz_opaque_callback_data":"wrd:'))->all();
}

function s1Webhook(string $wamid, string $status, array $extra = []): void
{
    config(['services.whatsapp.app_secret' => TEST_META_APP_SECRET]);
    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [], [[
        'id' => $wamid, 'status' => $status, 'timestamp' => (string) now()->timestamp, 'recipient_id' => S1_CUSTOMER, ...$extra,
    ]])))->assertOk();
}

// ── Transiciones ─────────────────────────────────────────────────────────

it('aplica la tabla de transiciones sin retrocesos', function (?string $current, string $incoming, bool $accepted, ?string $expected) {
    expect(DeliveryStatus::next($current, $incoming, $accepted))->toBe($expected);
})->with([
    'pendiente → enviado' => [null, 'sent', false, 'sent'],
    'en cola → fallo local' => ['queued', 'failed', false, 'failed'],
    'enviando → desconocido' => ['sending', 'unknown', false, 'unknown'],
    'desconocido → entregado' => ['unknown_outcome', 'delivered', true, 'delivered'],
    'desconocido → fallo de Meta' => ['unknown', 'failed', true, 'failed'],
    'enviado → entregado' => ['sent', 'delivered', true, 'delivered'],
    'enviado → fallo asíncrono' => ['sent', 'failed', true, 'failed'],
    'enviado ↛ desconocido' => ['sent', 'unknown', true, null],
    'entregado ↛ enviado' => ['delivered', 'sent', true, null],
    'entregado ↛ fallo tardío' => ['delivered', 'failed', true, null],
    'entregado → leído' => ['delivered', 'read', true, 'read'],
    'leído ↛ entregado' => ['read', 'delivered', true, null],
    'leído ↛ fallo' => ['read', 'failed', true, null],
    'fallo local terminal' => ['failed', 'delivered', false, null],
    'fallo asíncrono → entregado' => ['failed', 'delivered', true, 'delivered'],
    'fallo asíncrono ↛ enviado' => ['failed', 'sent', true, null],
    'fallo asíncrono → leído' => ['failed', 'read', true, 'read'],
]);

// ── Identidad canónica ───────────────────────────────────────────────────

it('agrega 57 solo a móviles colombianos de 10 dígitos que empiezan por 3', function (string $input, string $expected) {
    expect(Phone::reportRecipient($input))->toBe($expected);
})->with([
    ['3128340860', '573128340860'],
    ['573128340860', '573128340860'],
    ['+57 312 834 0860', '573128340860'],
    ['6012345678', '6012345678'],
    ['13055550123', '13055550123'],
    ['312834086', '312834086'],
]);

it('un teléfono sin indicativo se envía con 57, conserva la autorización y comparte el consentimiento con su forma canónica', function () {
    WhatsAppSession::touchInbound(S1_CUSTOMER);
    $order = s1Order(['customer_phone' => '3001112233']);

    $result = $this->reports->request($order, $this->actor);
    $delivery = $result->delivery->fresh();

    expect($result->code)->toBe(ReportRequestResult::QUEUED)
        ->and($order->fresh()->customer_phone)->toBe('3001112233') // la orden no se modifica
        ->and($delivery->recipient_phone)->toBe(S1_CUSTOMER)
        ->and(json_decode($delivery->request_body, true)['to'])->toBe(S1_CUSTOMER)
        ->and($delivery->status)->toBe('sent');

    // La revocación escrita sin indicativo resuelve al contacto canónico y bloquea.
    app(ConsentService::class)->revoke('3001112233', ContactConsent::PURPOSE_WORK_NOTIFICATIONS, ContactConsent::SOURCE_WHATSAPP);

    expect(ContactConsent::sole()->contact->phone)->toBe(S1_CUSTOMER)
        ->and($this->reports->authorizationProblem($order->fresh()))->toContain('no recibir comunicaciones operativas')
        // Los contactos existentes no se fusionan ni se modifican.
        ->and(Contact::where('phone', '3001112233')->exists())->toBeTrue();
});

// ── Instantánea exacta ───────────────────────────────────────────────────

it('envía byte a byte el cuerpo guardado: el hash cubre esos bytes y el endpoint usa el número emisor guardado', function () {
    WhatsAppSession::touchInbound(S1_CUSTOMER);
    $order = s1Order(['notes' => "Revisión ñandú 🚗 / frenos\nok"]);

    $this->reports->request($order, $this->actor);
    $delivery = WorkOrderReportDelivery::sole();
    [$sent] = s1ReportRequests()[0];

    expect($sent->body())->toBe($delivery->request_body)
        ->and(hash('sha256', $sent->body()))->toBe($delivery->content_sha256)
        ->and($sent->body())->toContain('ñandú')->toContain('🚗')->toContain('/ frenos')->not->toContain('\\u00f1')
        ->and($sent->url())->toContain('/' . TEST_CENTRAL_PNID . '/messages')
        ->and($delivery->sender_phone_number_id)->toBe(TEST_CENTRAL_PNID)
        ->and(WorkOrderReportService::parseCallbackData(json_decode($sent->body(), true)['biz_opaque_callback_data']))->toBe($delivery->id)
        ->and($delivery->only(['kind', 'status', 'message_type']))->toBe(['kind' => 'first', 'status' => 'sent', 'message_type' => 'text'])
        ->and($delivery->authorized_at)->not->toBeNull()
        ->and($delivery->attempted_at)->not->toBeNull()
        ->and($delivery->responded_at)->not->toBeNull();

    $message = WhatsAppMessage::find($delivery->whatsapp_message_id);
    expect($message->content)->toBe($delivery->report_text)
        ->and($message->delivery_status)->toBe('sent')
        ->and($message->wamid)->toBe($delivery->wamid);
});

it('la plantilla guarda nombre, idioma, parámetros y una representación legible', function () {
    $order = s1Order();

    $this->reports->request($order, $this->actor);
    $delivery = WorkOrderReportDelivery::sole();
    [$sent] = s1ReportRequests()[0];

    expect($delivery->only(['message_type', 'template_name', 'template_language']))->toBe(['message_type' => 'template', 'template_name' => 'informe_orden', 'template_language' => 'es_CO'])
        ->and($sent->body())->toBe($delivery->request_body)
        ->and($delivery->report_text)->toContain('QES443')->toContain('Taller Uno')->not->toContain('{{');
});

it('una instantánea alterada no se envía', function () {
    Queue::fake();
    $order = s1Order();
    $delivery = $this->reports->request($order, $this->actor)->delivery;

    DB::table('work_order_report_deliveries')->where('id', $delivery->id)->update(['request_body' => str_replace('QES443', 'XXX999', $delivery->request_body)]);
    s1Run($delivery->id);

    expect($delivery->fresh()->only(['status', 'error_code', 'authorized_at']))->toBe(['status' => 'failed', 'error_code' => 'snapshot_mismatch', 'authorized_at' => null])
        ->and(s1ReportRequests())->toBe([]);
});

// ── first / retry / resend e idempotencia ───────────────────────────────

it('send tras un éxito ofrece reenviar; cada reenvío con clave nueva crea una entrega y la misma clave no duplica', function () {
    $order = s1Order();
    $this->reports->request($order, $this->actor);

    $again = $this->reports->request($order, $this->actor);
    $first = $this->reports->request($order, $this->actor, WorkOrderReportService::MODE_RESEND, 'k-1');
    $double = $this->reports->request($order, $this->actor, WorkOrderReportService::MODE_RESEND, 'k-1');
    $second = $this->reports->request($order, $this->actor, WorkOrderReportService::MODE_RESEND, 'k-2');

    expect($again->code)->toBe(ReportRequestResult::ALREADY_SENT)
        ->and([$first->code, $double->code, $second->code])->toBe([ReportRequestResult::QUEUED, ReportRequestResult::DUPLICATE_REQUEST, ReportRequestResult::QUEUED])
        ->and($double->delivery->id)->toBe($first->delivery->id)
        ->and(WorkOrderReportDelivery::orderBy('id')->pluck('kind')->all())->toBe(['first', 'resend', 'resend'])
        ->and(WorkOrderReportDelivery::pluck('status')->unique()->all())->toBe(['sent'])
        ->and(s1ReportRequests())->toHaveCount(3);
});

it('resend exige un envío previo y un botón con revisión antigua no envía', function () {
    $order = s1Order();

    expect($this->reports->request($order, $this->actor, WorkOrderReportService::MODE_RESEND, 'k-x')->code)->toBe(ReportRequestResult::NOT_SENT_YET)
        ->and($this->reports->request($order, $this->actor, WorkOrderReportService::MODE_SEND, 'k-y', $order->revision + 1)->code)->toBe(ReportRequestResult::STALE_REVISION)
        ->and(WorkOrderReportDelivery::count())->toBe(0);
});

it('un reenvío fallido no borra el éxito anterior de la misma revisión', function () {
    $order = s1Order();
    $this->reports->request($order, $this->actor);

    $this->meta = 'reject';
    $this->reports->request($order, $this->actor, WorkOrderReportService::MODE_RESEND, 'k-1');

    expect(WorkOrderReportDelivery::orderBy('id')->pluck('status')->all())->toBe(['sent', 'failed'])
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT);
});

it('una corrección deja la nueva revisión pendiente y conserva el historial', function () {
    $order = s1Order();
    $this->reports->request($order, $this->actor);

    $this->orders->updateCustomer($order, $this->actor, ['customer_phone' => S1_CUSTOMER, 'customer_name' => 'Ana']);

    expect($order->fresh()->report_status)->toBe(WorkOrder::REPORT_PENDING)
        ->and(WorkOrderReportDelivery::sole()->status)->toBe('sent');

    $next = $this->reports->request($order->fresh(), $this->actor);
    expect($next->delivery->only(['kind', 'order_revision']))->toBe(['kind' => 'first', 'order_revision' => $order->fresh()->revision]);
});

it('una entrega en cola de una revisión anterior se cierra al pedir la vigente', function () {
    Queue::fake();
    $order = s1Order();
    $old = $this->reports->request($order, $this->actor)->delivery;

    $this->orders->updateCustomer($order, $this->actor, ['customer_phone' => S1_CUSTOMER, 'customer_name' => 'Ana']);
    $new = $this->reports->request($order->fresh(), $this->actor);

    expect($old->fresh()->only(['status', 'error_code']))->toBe(['status' => 'failed', 'error_code' => 'stale_revision'])
        ->and($new->code)->toBe(ReportRequestResult::QUEUED);
});

// ── Resultados del envío ─────────────────────────────────────────────────

it('rechazo de Meta: fallo definitivo, mensaje fallido y reintento permitido', function () {
    $this->meta = 'reject';
    $order = s1Order();
    $delivery = $this->reports->request($order, $this->actor)->delivery->fresh();

    expect($delivery->only(['status', 'error_code', 'wamid']))->toBe(['status' => 'failed', 'error_code' => 'meta_rejected', 'wamid' => null])
        ->and(WhatsAppMessage::find($delivery->whatsapp_message_id)->delivery_status)->toBe('failed')
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_FAILED);

    $this->meta = 'ok';
    expect($this->reports->request($order, $this->actor)->delivery->kind)->toBe('retry');
});

it('conexión rechazada antes de enviar es un fallo definitivo', function () {
    $this->meta = 'refused';
    $delivery = $this->reports->request(s1Order(), $this->actor)->delivery->fresh();

    expect($delivery->status)->toBe('failed');
});

it('timeout o respuesta sin WAMID: resultado desconocido, sin reintento automático; reenvío solo explícito tras la espera', function (string $mode) {
    $this->meta = $mode;
    $order = s1Order();
    $delivery = $this->reports->request($order, $this->actor)->delivery->fresh();

    expect($delivery->only(['status', 'error_code']))->toBe(['status' => 'unknown_outcome', 'error_code' => 'no_response'])
        ->and(WhatsAppMessage::find($delivery->whatsapp_message_id)->delivery_status)->toBe('unknown')
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_UNKNOWN)
        ->and($this->reports->request($order, $this->actor)->code)->toBe(ReportRequestResult::OUTCOME_UNKNOWN)
        ->and($this->reports->request($order, $this->actor, WorkOrderReportService::MODE_RESEND, 'k-1')->code)->toBe(ReportRequestResult::RESEND_TOO_EARLY);

    $this->meta = 'ok';
    $this->travel(WorkOrderReportService::RESEND_UNKNOWN_AFTER_MINUTES + 1)->minutes();
    $resend = $this->reports->request($order, $this->actor, WorkOrderReportService::MODE_RESEND, 'k-2');

    expect($resend->delivery->fresh()->only(['kind', 'acknowledged_unknown', 'status']))->toBe(['kind' => 'resend', 'acknowledged_unknown' => true, 'status' => 'sent'])
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT);
})->with(['timeout', 'noid']);

// ── Compromiso T1 / T2 ───────────────────────────────────────────────────

it('una revocación confirmada antes de T2 impide el envío', function () {
    Queue::fake();
    $order = s1Order();
    $delivery = $this->reports->request($order, $this->actor)->delivery;

    app(ConsentService::class)->revoke(S1_CUSTOMER, ContactConsent::PURPOSE_WORK_NOTIFICATIONS, ContactConsent::SOURCE_WHATSAPP);
    s1Run($delivery->id);

    expect($delivery->fresh()->only(['status', 'error_code', 'attempted_at', 'whatsapp_message_id']))->toBe(['status' => 'failed', 'error_code' => 'not_authorized', 'attempted_at' => null, 'whatsapp_message_id' => null])
        ->and(s1ReportRequests())->toBe([]);
});

it('una corrección o un cambio de número emisor antes de T2 impiden el envío', function (string $change, string $code) {
    Queue::fake();
    $order = s1Order();
    $delivery = $this->reports->request($order, $this->actor)->delivery;

    match ($change) {
        'correction' => $this->orders->updateCustomer($order, $this->actor, ['customer_phone' => S1_CUSTOMER, 'customer_name' => 'Ana']),
        'sender' => config(['services.whatsapp.phone_number_id' => 'pnid_otro']),
    };
    s1Run($delivery->id);

    expect($delivery->fresh()->only(['status', 'error_code']))->toBe(['status' => 'failed', 'error_code' => $code])
        ->and(s1ReportRequests())->toBe([]);
})->with([
    'corrección' => ['correction', 'stale_revision'],
    'número emisor' => ['sender', 'sender_changed'],
]);

it('un cambio confirmado durante la llamada HTTP no altera lo enviado: la revisión nueva queda pendiente', function () {
    $order = s1Order();
    Http::fake(function () use ($order) {
        // Corrección concurrente mientras la petición está en curso (después de T2).
        $this->orders->updateCustomer($order->fresh(), $this->actor, ['customer_phone' => S1_CUSTOMER, 'customer_name' => 'Ana']);

        return Http::response(['messages' => [['id' => 'wamid.inflight']]]);
    });

    $delivery = $this->reports->request($order, $this->actor)->delivery->fresh();

    expect($delivery->only(['status', 'order_revision']))->toBe(['status' => 'sent', 'order_revision' => $order->revision])
        ->and($order->fresh()->revision)->toBe($order->revision + 1)
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_PENDING);
});

// ── Conciliación ─────────────────────────────────────────────────────────

it('tomada sin iniciar HTTP: interrupted_before_send, sin mensaje, y el reintento es una entrega nueva', function () {
    Queue::fake();
    $order = s1Order();
    $delivery = $this->reports->request($order, $this->actor)->delivery;
    (new SendWorkOrderReport($delivery->id))->claim();

    $this->travel(WorkOrderReportService::STALE_AFTER_MINUTES + 1)->minutes();
    WorkOrderReportService::syncReportStatus($order->id);

    expect($delivery->fresh()->only(['status', 'error_code', 'whatsapp_message_id']))->toBe(['status' => 'failed', 'error_code' => 'interrupted_before_send', 'whatsapp_message_id' => null])
        ->and(WhatsAppMessage::where('customer_phone', S1_CUSTOMER)->count())->toBe(0);

    $retry = $this->reports->request($order, $this->actor, WorkOrderReportService::MODE_SEND, 'k-retry');
    expect($retry->delivery->kind)->toBe('retry')
        ->and(WorkOrderReportDelivery::count())->toBe(2);
});

it('un job lento que ya pasó T1 no envía si la conciliación cerró la entrega; y al revés, la conciliación no toca una entrega iniciada', function () {
    Queue::fake();
    $order = s1Order();
    $slow = $this->reports->request($order, $this->actor)->delivery;
    $job = new SendWorkOrderReport($slow->id);
    $job->claim();

    $this->travel(WorkOrderReportService::STALE_AFTER_MINUTES + 1)->minutes();
    WorkOrderReportService::syncReportStatus($order->id);
    app()->call([$job, 'gateAndSend']);

    expect($slow->fresh()->status)->toBe('failed')
        ->and(s1ReportRequests())->toBe([]);

    $fast = $this->reports->request($order, $this->actor, WorkOrderReportService::MODE_SEND, 'k-fast')->delivery;
    $job = new SendWorkOrderReport($fast->id);
    $job->claim();
    app()->call([$job, 'gateAndSend']);
    $this->travel(WorkOrderReportService::STALE_AFTER_MINUTES + 1)->minutes();
    WorkOrderReportService::syncReportStatus($order->id);

    expect($fast->fresh()->status)->toBe('sent');
});

it('iniciada sin respuesta: sent si el mensaje obtuvo WAMID; si no, resultado desconocido', function (?string $wamid, string $expected) {
    Queue::fake();
    $order = s1Order();
    $delivery = $this->reports->request($order, $this->actor)->delivery;
    $message = WhatsAppMessage::create(['context_type' => 'guest', 'context_key' => 'guest', 'customer_phone' => S1_CUSTOMER, 'role' => 'assistant', 'content' => 'x', 'delivery_status' => 'sending', 'wamid' => $wamid]);
    $delivery->forceFill(['authorized_at' => now(), 'attempted_at' => now(), 'whatsapp_message_id' => $message->id])->save();

    $this->travel(WorkOrderReportService::STALE_AFTER_MINUTES + 1)->minutes();
    WorkOrderReportService::syncReportStatus($order->id);

    expect($delivery->fresh()->status)->toBe($expected)
        ->and($message->fresh()->delivery_status)->toBe($expected === 'sent' ? 'sent' : 'unknown');
})->with([
    'con WAMID' => ['wamid.recovered', 'sent'],
    'sin WAMID' => [null, 'unknown_outcome'],
]);

// ── Webhooks ─────────────────────────────────────────────────────────────

it('un resultado desconocido se resuelve por biz_opaque_callback_data y fija el WAMID', function () {
    $this->meta = 'timeout';
    $order = s1Order();
    $delivery = $this->reports->request($order, $this->actor)->delivery->fresh();

    s1Webhook('wamid.late.1', 'delivered', ['biz_opaque_callback_data' => WorkOrderReportService::callbackData($delivery->id)]);

    $delivery->refresh();
    expect($delivery->only(['status', 'wamid', 'attempted_at']))->toMatchArray(['status' => 'delivered', 'wamid' => 'wamid.late.1'])
        ->and($delivery->error_code)->toBe('no_response') // trazabilidad del origen
        ->and(WhatsAppMessage::find($delivery->whatsapp_message_id)->only(['wamid', 'delivery_status']))->toBe(['wamid' => 'wamid.late.1', 'delivery_status' => 'delivered'])
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT);
});

it('sin correlación válida el webhook no cambia nada', function (array $extra) {
    $this->meta = 'timeout';
    $delivery = $this->reports->request(s1Order(), $this->actor)->delivery->fresh();

    s1Webhook('wamid.other', 'delivered', array_map(fn ($v) => $v === '@callback' ? WorkOrderReportService::callbackData($delivery->id) : $v, $extra));

    expect($delivery->fresh()->only(['status', 'wamid']))->toBe(['status' => 'unknown_outcome', 'wamid' => null]);
})->with([
    'sin callback ni WAMID conocido' => [[]],
    'firma falsificada' => [['biz_opaque_callback_data' => 'wrd:1:000000000000']],
    'otro destinatario' => [['biz_opaque_callback_data' => '@callback', 'recipient_id' => '573009999999']],
]);

it('un fallo local definitivo no cambia por un webhook', function () {
    $this->meta = 'refused';
    $delivery = $this->reports->request(s1Order(), $this->actor)->delivery->fresh();

    s1Webhook('wamid.ghost', 'delivered', ['biz_opaque_callback_data' => WorkOrderReportService::callbackData($delivery->id)]);

    expect($delivery->fresh()->only(['status', 'wamid']))->toBe(['status' => 'failed', 'wamid' => null]);
});

it('el estado del mensaje no retrocede con webhooks atrasados o duplicados', function () {
    $delivery = $this->reports->request(s1Order(), $this->actor)->delivery->fresh();

    foreach (['read', 'read', 'delivered', 'sent'] as $status) {
        s1Webhook($delivery->wamid, $status);
    }
    s1Webhook($delivery->wamid, 'failed', ['errors' => [['code' => 131026, 'title' => 'Late']]]);

    expect(WhatsAppMessage::find($delivery->whatsapp_message_id)->delivery_status)->toBe('read')
        ->and($delivery->fresh()->status)->toBe('read');
});

// ── Historial de la IA y panel ───────────────────────────────────────────

it('el historial de la IA excluye mensajes no confirmados como enviados', function () {
    $phone = '573009990000';
    foreach ([['A', 'sent', 'assistant'], ['B', 'failed', 'assistant'], ['C', 'unknown', 'assistant'], ['D', 'sending', 'assistant'], ['E', null, 'user']] as [$content, $status, $role]) {
        WhatsAppMessage::create(['context_type' => 'guest', 'context_key' => 'guest', 'customer_phone' => $phone, 'role' => $role, 'content' => $content, 'delivery_status' => $status]);
    }

    $job = new ProcessWhatsAppMessage($phone, 'hola', 'wamid.in', 'text');
    $history = (fn () => $this->history(ConversationContext::guest()))->call($job);

    expect(array_column($history, 'content'))->toBe(['A', 'E']);
});

it('el panel usa el estado persistido: una caché antigua no prevalece', function () {
    $make = fn (?string $status) => WhatsAppMessage::create(['context_type' => 'guest', 'context_key' => 'guest', 'customer_phone' => S1_CUSTOMER, 'role' => 'assistant', 'content' => 'x', 'delivery_status' => $status]);
    [$delivered, $awaiting, $unknown] = [$make('delivered'), $make(null), $make('unknown')];
    WhatsAppStatusTracker::setStatusForMessage($delivered->id, 'failed');
    WhatsAppStatusTracker::markPending($awaiting->id);

    $chat = app(WhatsAppChatCenter::class);
    $chat->messages = collect([$delivered, $awaiting, $unknown]);
    $chat->getMessageStatuses();

    expect($chat->messageStatus($delivered)['icon'])->toBe('✓✓')
        ->and($chat->messageStatus($awaiting)['icon'])->toBe('⏱️')
        ->and($chat->messageStatus($unknown)['icon'])->toBe('?');
});

// ── Botones de WhatsApp ──────────────────────────────────────────────────

/** Id del último botón de informe enviado al mecánico. */
function s1LastReportButton(): ?string
{
    $ids = collect(Http::recorded())
        ->map(fn ($pair) => json_decode($pair[0]->body(), true)['interactive']['action']['buttons'][0]['reply']['id'] ?? null)
        ->filter(fn ($id) => $id && str_starts_with($id, WorkshopReportHandler::PREFIX));

    return $ids->last();
}

it('«Reenviar informe» por WhatsApp: botón con clave propia, doble pulsación sin duplicar, gestor ajeno rechazado', function () {
    $order = s1Order();
    $this->reports->request($order, $this->actor);
    $handler = app(WorkshopReportHandler::class);

    $handler->sendPrompt($order, S1_MECHANIC);
    $button = s1LastReportButton();
    expect($button)->toStartWith("wor:r:{$order->id}:{$order->revision}:");

    $handler->handle(S1_MECHANIC, $button, 'wamid.press.1');
    $handler->handle(S1_MECHANIC, $button, 'wamid.press.2');

    $other = StoreManager::create(['store_id' => Store::factory()->subscribed()->create()->id, 'phone' => '573109999999', 'name' => 'Otro']);
    $handler->handle($other->phone, str_replace(substr($button, -12), 'aaaaaaaaaaaa', $button), 'wamid.press.3');

    expect(WorkOrderReportDelivery::orderBy('id')->pluck('kind')->all())->toBe(['first', 'resend'])
        ->and(WorkOrderReportDelivery::where('kind', 'resend')->sole()->requested_by_store_manager_id)->toBe($this->mechanic->id);
});

it('un botón con revisión antigua no envía y ofrece la acción vigente', function () {
    $order = s1Order();
    $this->reports->request($order, $this->actor);
    app(WorkshopReportHandler::class)->sendPrompt($order, S1_MECHANIC);
    $old = s1LastReportButton();

    $this->orders->updateCustomer($order, $this->actor, ['customer_phone' => S1_CUSTOMER, 'customer_name' => 'Ana']);
    app(WorkshopReportHandler::class)->handle(S1_MECHANIC, $old, 'wamid.old');

    expect(WorkOrderReportDelivery::count())->toBe(1)
        ->and(s1LastReportButton())->toStartWith("wor:s:{$order->id}:" . $order->fresh()->revision . ':');
});

it('repetir el botón «Autorizó el envío» no crea otra entrega; tras enviarse ofrece reenviar', function () {
    $order = s1Order();
    $id = "woa:yes:{$order->id}:{$order->customer_phone}";

    app(WorkshopButtonHandler::class)->handle(S1_MECHANIC, $id, 'wamid.woa.1');
    app(WorkshopButtonHandler::class)->handle(S1_MECHANIC, $id, 'wamid.woa.1');
    app(WorkshopButtonHandler::class)->handle(S1_MECHANIC, $id, 'wamid.woa.2');

    expect(WorkOrderReportDelivery::count())->toBe(1)
        ->and(s1LastReportButton())->toStartWith("wor:r:{$order->id}:");
});

// ── Arquitectura y migraciones ───────────────────────────────────────────

it('solo WorkOrderReportService crea entregas y encola su envío', function () {
    $offenders = collect(\Illuminate\Support\Facades\File::allFiles(app_path()))
        ->filter(fn ($file) => preg_match('/SendWorkOrderReport::dispatch|WorkOrderReportDelivery::create\(/', $file->getContents()))
        ->map(fn ($file) => str_replace('\\', '/', $file->getRelativePathname()))
        ->values()
        ->all();

    expect($offenders)->toBe(['Services/Workshop/WorkOrderReportService.php']);
});

it('M2a: las órdenes nuevas toman el default transitorio finalized (ningún código usa aún el estado)', function () {
    $order = s1Order();

    expect(DB::table('work_orders')->where('id', $order->id)->value('status'))->toBe('finalized');
});
