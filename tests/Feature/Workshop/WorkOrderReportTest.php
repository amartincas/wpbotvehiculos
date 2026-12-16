<?php

/*
 * Envío del informe de una orden: separado del registro, con validación de
 * teléfono, autorización y plantilla; cada intento queda registrado.
 */

use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSession;
use App\Models\WhatsAppTemplate;
use App\Models\WorkOrder;
use App\Models\WorkOrderReportDelivery;
use App\Services\Identity\IdentityService;
use App\Services\Workshop\ReportAuthorizationEvidence;
use App\Services\Workshop\ReportRequestResult;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderException;
use App\Services\Workshop\WorkOrderReportService;
use App\Services\Workshop\WorkOrderService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

const CUSTOMER = '573001112233';

beforeEach(function () {
    $this->metaOk = true;
    Http::fake(fn () => $this->metaOk
        ? Http::response(['messages' => [['id' => 'wamid.report.' . uniqid()]]])
        : Http::response(['error' => ['message' => 'Recipient not on WhatsApp', 'code' => 131026]], 400));

    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller A']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => '573101111111', 'name' => 'Mecánico']);
    $this->actor = WorkOrderActor::whatsapp($this->mechanic);
    $this->orders = app(WorkOrderService::class);
    $this->reports = app(WorkOrderReportService::class);
});

function newOrder(array $overrides = [], bool $declared = false): WorkOrder
{
    $order = test()->orders->register(test()->actor, [
        'plate' => 'ABC123',
        'mileage' => 85000,
        'services' => [['description' => 'Cambio de aceite', 'cost' => 85000]],
        ...$overrides,
    ], $declared ? ReportAuthorizationEvidence::whatsappButton('wamid.btn', 'test') : null)->order;
    $order = finalizeOrder($order);

    // Como al aprobar con «Aprobar y enviar»: declaración + solicitud del informe.
    if ($declared) {
        test()->reports->request($order, test()->actor);
    }

    return $order;
}

function declared(): ReportAuthorizationEvidence
{
    return ReportAuthorizationEvidence::panelAction('test');
}

it('el cliente no registrado recibe el informe por la plantilla aprobada de la plataforma', function () {
    approvedReportTemplate();

    $order = newOrder(['customer_phone' => CUSTOMER], declared: true);

    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/' . TEST_CENTRAL_PNID . '/messages')
        && $r['to'] === CUSTOMER
        && $r['type'] === 'template'
        && $r['template']['name'] === 'informe_orden'
        && array_column($r['template']['components'][0]['parameters'], 'text') === [
            'ABC123', 'Taller A', $order->service_date->format('Y-m-d'), 'Cambio de aceite',
        ]);

    $delivery = WorkOrderReportDelivery::sole();
    expect(app(IdentityService::class)->resolve(CUSTOMER)->isUnregistered())->toBeTrue()
        ->and($delivery->only(['work_order_id', 'recipient_phone', 'channel', 'template_name', 'status', 'requested_via']))->toBe([
            'work_order_id' => $order->id, 'recipient_phone' => CUSTOMER, 'channel' => 'template',
            'template_name' => 'informe_orden', 'status' => 'sent', 'requested_via' => 'whatsapp',
        ])
        ->and($delivery->wamid)->toStartWith('wamid.report.')
        ->and($delivery->attempted_at)->not->toBeNull()
        ->and($delivery->requested_by_store_manager_id)->toBe($this->mechanic->id)
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT)
        // Queda en el historial del destinatario (contacto sin registro), ligado al intento.
        ->and(WhatsAppMessage::find($delivery->whatsapp_message_id)->context_key)->toBe('guest');
});

it('la plantilla usa solo placa, taller, fecha y trabajos: una orden sin datos opcionales se envía completa', function () {
    approvedReportTemplate();

    // Sin marca, modelo, año, kilometraje, costos, observaciones ni próximo mantenimiento.
    $order = newOrder([
        'customer_phone' => CUSTOMER,
        'mileage' => null,
        'services' => [['description' => 'Cambio de aceite', 'cost' => null], ['description' => 'Rotación de llantas', 'cost' => null]],
    ], declared: true);

    $params = array_column(Http::recorded(fn (HttpRequest $r) => ($r['type'] ?? null) === 'template')->sole()[0]['template']['components'][0]['parameters'], 'text');

    expect($params)->toBe(['ABC123', 'Taller A', $order->service_date->format('Y-m-d'), 'Cambio de aceite; Rotación de llantas'])
        ->and($params)->not->toContain('-')
        ->and(WorkOrderReportDelivery::sole()->status)->toBe('sent');
});

it('los datos opcionales se conservan para otros usos: costos en services_detail y en el texto completo', function () {
    $order = newOrder(['services' => [['description' => 'Cambio de aceite', 'cost' => 85000], ['description' => 'Revisión', 'cost' => null]]]);
    $fields = app(\App\Services\Workshop\WorkOrderReportFormatter::class)->fields($order);

    expect($fields['services'])->toBe('Cambio de aceite; Revisión')
        ->and($fields['services_detail'])->toBe('Cambio de aceite ($85.000); Revisión')
        ->and($fields['mileage'])->toBe('85.000 km')
        ->and(app(\App\Services\Workshop\WorkOrderReportFormatter::class)->text($order))->toContain('Cambio de aceite: $85.000');
});

it('con la ventana de 24 h abierta envía el informe completo como texto, sin plantilla', function () {
    WhatsAppSession::touchInbound(CUSTOMER);

    newOrder(['customer_phone' => CUSTOMER, 'notes' => 'Revisar frenos pronto'], declared: true);

    Http::assertSent(fn (HttpRequest $r) => $r['type'] === 'text'
        && str_contains($r['text']['body'], 'Informe de trabajo')
        && str_contains($r['text']['body'], 'ABC123')
        && str_contains($r['text']['body'], 'Cambio de aceite: $85.000')
        && str_contains($r['text']['body'], 'Revisar frenos pronto'));
    expect(WorkOrderReportDelivery::sole()->channel)->toBe('text');
});

it('sin plantilla aprobada (y fuera de la ventana) no envía y deja el informe pendiente', function () {
    WhatsAppTemplate::create(['name' => 'informe_pendiente', 'body_preview' => 'x', 'language' => 'es_CO', 'type' => 'utility', 'purpose' => WhatsAppTemplate::PURPOSE_WORK_ORDER_REPORT]);

    $order = newOrder(['customer_phone' => CUSTOMER], declared: true);

    expect($this->reports->request($order, $this->actor)->code)->toBe(ReportRequestResult::TEMPLATE_UNAVAILABLE)
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_PENDING)
        ->and(WorkOrderReportDelivery::count())->toBe(0);
    Http::assertNothingSent();
});

it('valida teléfono y autorización antes de enviar', function () {
    approvedReportTemplate();

    $withoutPhone = newOrder();
    $withoutAuthorization = newOrder(['plate' => 'XYZ987', 'customer_phone' => CUSTOMER]);

    expect($this->reports->request($withoutPhone, $this->actor)->code)->toBe(ReportRequestResult::MISSING_PHONE)
        ->and($this->reports->request($withoutAuthorization, $this->actor)->code)->toBe(ReportRequestResult::NOT_AUTHORIZED);
    Http::assertNothingSent();
});

it('envío posterior: agregar el teléfono y solicitar el informe no duplica la orden', function () {
    approvedReportTemplate();
    $order = newOrder();

    $this->orders->updateCustomer($order, $this->actor, ['customer_phone' => CUSTOMER], declared());
    $result = $this->reports->request($order, $this->actor);

    expect($result->ok())->toBeTrue()
        ->and(WorkOrder::count())->toBe(1)
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT);
});

it('no envía dos veces el mismo informe al mismo número', function () {
    approvedReportTemplate();
    $order = newOrder(['customer_phone' => CUSTOMER], declared: true);

    $again = $this->reports->request($order, $this->actor);

    expect($again->code)->toBe(ReportRequestResult::ALREADY_SENT)
        ->and(WorkOrderReportDelivery::count())->toBe(1);
    Http::assertSentCount(1);
});

it('registra un intento fallido y permite reintentarlo sin duplicar la orden', function () {
    approvedReportTemplate();
    $this->metaOk = false;

    $order = newOrder(['customer_phone' => CUSTOMER], declared: true);

    expect($order->fresh()->report_status)->toBe(WorkOrder::REPORT_FAILED)
        ->and(WorkOrderReportDelivery::sole()->only(['status', 'error', 'error_code', 'kind']))->toBe(['status' => 'failed', 'error' => 'Recipient not on WhatsApp', 'error_code' => 'meta_rejected', 'kind' => 'first']);

    $this->metaOk = true;
    $retry = $this->reports->request($order, $this->actor);

    expect($retry->ok())->toBeTrue()
        ->and(WorkOrderReportDelivery::orderBy('id')->pluck('status')->all())->toBe(['failed', 'sent'])
        ->and(WorkOrderReportDelivery::orderBy('id')->pluck('kind')->all())->toBe(['first', 'retry'])
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT)
        ->and(WorkOrder::count())->toBe(1);
});

it('una solicitud simultánea en curso no crea otro intento', function () {
    approvedReportTemplate();
    $order = newOrder(['customer_phone' => CUSTOMER]);
    $this->orders->updateCustomer($order, $this->actor, ['customer_phone' => CUSTOMER], declared());

    $lock = \Illuminate\Support\Facades\Cache::lock("work-order-report:{$order->id}", 30);
    $lock->get();

    expect($this->reports->request($order, $this->actor)->code)->toBe(ReportRequestResult::IN_PROGRESS)
        ->and(WorkOrderReportDelivery::count())->toBe(0);

    $lock->release();
});

it('una revocación posterior de las comunicaciones operativas bloquea el envío', function () {
    approvedReportTemplate();
    $order = newOrder(['customer_phone' => CUSTOMER]);
    $this->orders->updateCustomer($order, $this->actor, ['customer_phone' => CUSTOMER], declared());

    app(\App\Services\Identity\ConsentService::class)->revoke(CUSTOMER, \App\Models\ContactConsent::PURPOSE_WORK_NOTIFICATIONS, \App\Models\ContactConsent::SOURCE_WHATSAPP);

    expect($this->reports->request($order, $this->actor)->code)->toBe(ReportRequestResult::NOT_AUTHORIZED);
});

it('un taller no puede solicitar el informe de una orden de otro taller', function () {
    approvedReportTemplate();
    $order = newOrder(['customer_phone' => CUSTOMER]);
    $other = StoreManager::create(['store_id' => Store::factory()->subscribed()->create()->id, 'phone' => '573109999999', 'name' => 'x']);

    expect(fn () => $this->reports->request($order, WorkOrderActor::whatsapp($other)))->toThrow(WorkOrderException::class);
});

it('los estados de Meta del webhook actualizan el intento sin retroceder', function () {
    approvedReportTemplate();
    config(['services.whatsapp.app_secret' => TEST_META_APP_SECRET]);
    $order = newOrder(['customer_phone' => CUSTOMER], declared: true);
    $delivery = WorkOrderReportDelivery::sole();

    $status = fn (string $s, array $extra = []) => postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [], [[
        'id' => $delivery->wamid, 'status' => $s, 'timestamp' => (string) now()->timestamp, 'recipient_id' => CUSTOMER, ...$extra,
    ]])))->assertOk();

    $status('read');
    $status('delivered'); // llega tarde: no retrocede
    $status('sent');
    $status('failed', ['errors' => [['code' => 131026, 'title' => 'Late']]]); // tras leído: no deshace la entrega
    expect($delivery->fresh()->status)->toBe('read')
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT);
});

it('un fallo reportado por Meta marca el intento y el informe como fallidos', function () {
    approvedReportTemplate();
    config(['services.whatsapp.app_secret' => TEST_META_APP_SECRET]);
    $order = newOrder(['customer_phone' => CUSTOMER], declared: true);
    $delivery = WorkOrderReportDelivery::sole();

    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [], [[
        'id' => $delivery->wamid, 'status' => 'failed', 'timestamp' => (string) now()->timestamp, 'recipient_id' => CUSTOMER,
        'errors' => [['code' => 131026, 'title' => 'Message undeliverable']],
    ]])))->assertOk();

    expect($delivery->fresh()->only(['status', 'error']))->toBe(['status' => 'failed', 'error' => 'Message undeliverable'])
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_FAILED);
});
