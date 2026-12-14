<?php

use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSession;
use App\Models\WhatsAppTemplate;
use App\Services\Admin\StoreAdminService;
use App\Services\Billing\SubscriptionService;
use App\Services\Registration\RegistrantNotifier;
use App\Services\Registration\WorkshopActivationNotifier;
use App\Services\Registration\WorkshopRegistrationService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Billing/helpers.php';

const WA_PHONE = '573001234567';

beforeEach(function () {
    Queue::fake()->except([App\Jobs\SendRegistrantNotification::class]);
    config(['services.whatsapp.graph_version' => 'v20.0']);
    enforcePaymentRule();
    $this->metaOk = true;
    Http::fake(['graph.facebook.com/*' => fn () => $this->metaOk
        ? Http::response(['messages' => [['id' => 'wamid.out.' . uniqid('', true)]]])
        : Http::response(['error' => ['message' => 'boom', 'code' => 131026]], 400)]);

    $this->admin = billingAdmin();
    $this->stores = app(StoreAdminService::class);
    $this->billing = app(SubscriptionService::class);
});

/** Taller registrado por WhatsApp y aprobado (pendiente, sin operar). */
function waApprovedStore(object $test): Store
{
    $registrations = app(WorkshopRegistrationService::class);
    $draft = $registrations->propose(WA_PHONE, ['workshop_name' => 'AMC Autos', 'city' => 'Cali', 'person_name' => 'Axel Martín']);
    $store = $registrations->confirm(WA_PHONE, $draft['nonce'], 1, 'wamid.c')->store;

    return $test->stores->approve($store, $test->admin);
}

function waOpenWindow(): void
{
    WhatsAppSession::touchInbound(WA_PHONE);
}

/** Activa la suscripción pagada habilitando el taller (flujo del panel). */
function waActivate(object $test, Store $store): void
{
    $test->billing->activate($store, validatedPayment($store, $test->admin), $test->admin, enableStore: true);
}

function waActivationTexts(): Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === WA_PHONE && str_contains($r->data()['text']['body'] ?? '', 'ya está activo'))
        ->map(fn ($p) => $p[0]->data()['text']['body'])->values();
}

function waTemplates(): Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === WA_PHONE && ($r->data()['type'] ?? null) === 'template'
        && ($r->data()['template']['name'] ?? null) === 'taller_activado')->map(fn ($p) => $p[0]->data())->values();
}

function waNotices(Store $store): Illuminate\Support\Collection
{
    return StoreAuditEvent::where('store_id', $store->id)->where('action', StoreAuditEvent::STORE_ACTIVATION_NOTIFIED)->get();
}

function waActivationTemplate(): WhatsAppTemplate
{
    return WhatsAppTemplate::create([
        'name' => 'taller_activado', 'body_preview' => WorkshopActivationNotifier::SUGGESTED_BODY, 'language' => 'es_CO',
        'type' => 'utility', 'purpose' => WhatsAppTemplate::PURPOSE_WORKSHOP_ACTIVATED, 'meta_status' => WhatsAppTemplate::META_APPROVED,
        'parameters_map' => ['1' => 'person_name', '2' => 'store_name', '3' => 'valid_until'],
    ]);
}

it('aprobar sin activar no envía el aviso de taller activo', function () {
    waOpenWindow();
    $store = waApprovedStore($this);

    $approval = Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === WA_PHONE && str_contains($r->data()['text']['body'] ?? '', 'fue aprobado'))
        ->map(fn ($p) => $p[0]->data()['text']['body'])->sole();

    expect($store->canOperateWorkshop())->toBeFalse()
        ->and($approval)->toContain('todavía no está habilitado para operar')
        ->and(waActivationTexts())->toHaveCount(0)
        ->and(waNotices($store))->toHaveCount(0);
});

it('activación pagada con la ventana abierta: un único aviso de texto al responsable, con la vigencia', function () {
    waOpenWindow();
    $store = waApprovedStore($this);

    waActivate($this, $store); // activate() + enable() anidado: un solo aviso

    $subscription = $store->subscriptions()->sole();
    $until = $subscription->ends_at->copy()->setTimezone('America/Bogota')->format('d/m/Y H:i');
    $text = waActivationTexts()->sole();

    expect($store->fresh()->status)->toBe(Store::STATUS_ACTIVE)
        ->and($text)->toContain('¡Tu taller «AMC Autos» ya está activo!')
        ->and($text)->toContain("Vigencia: hasta el {$until} (hora Bogotá).")
        ->and(waNotices($store)->sole()->after['outcome'])->toBe(RegistrantNotifier::SENT_TEXT)
        ->and(WhatsAppMessage::where('customer_phone', WA_PHONE)->where('content', $text)->sole()->context_key)->toBe("store:{$store->id}");
});

it('fuera de la ventana usa la plantilla Utility workshop_activated con sus variables', function () {
    waActivationTemplate();
    $store = waApprovedStore($this);

    waActivate($this, $store);

    $template = waTemplates()->sole();
    $params = array_column($template['template']['components'][0]['parameters'], 'text');
    expect($params[0])->toBe('Axel Martín')
        ->and($params[1])->toBe('AMC Autos')
        ->and($params[2])->toStartWith('hasta el ')
        ->and(waActivationTexts())->toHaveCount(0)
        ->and(waNotices($store)->sole()->after['outcome'])->toBe(RegistrantNotifier::SENT_TEMPLATE);
});

it('fuera de la ventana y sin plantilla: no envía nada, lo registra y la activación se mantiene', function () {
    $store = waApprovedStore($this);

    waActivate($this, $store);

    expect($store->fresh()->canOperateWorkshop())->toBeTrue()
        ->and(waActivationTexts())->toHaveCount(0)
        ->and(waNotices($store)->sole()->after['outcome'])->toBe(RegistrantNotifier::TEMPLATE_UNAVAILABLE);
});

it('si WhatsApp rechaza el envío, la activación NO se revierte y el fallo queda auditado', function () {
    waOpenWindow();
    $store = waApprovedStore($this);
    $this->metaOk = false;

    waActivate($this, $store);

    expect($store->fresh()->status)->toBe(Store::STATUS_ACTIVE)
        ->and($store->fresh()->canOperateWorkshop())->toBeTrue()
        ->and(waNotices($store)->sole()->after['outcome'])->toBe(RegistrantNotifier::SEND_FAILED);
});

it('si la transacción se revierte, no se avisa', function () {
    waOpenWindow();
    $store = waApprovedStore($this);
    $payment = validatedPayment($store, $this->admin);

    DB::beginTransaction();
    $this->billing->activate($store, $payment, $this->admin, enableStore: true);
    DB::rollBack();

    expect($store->fresh()->status)->toBe(Store::STATUS_PENDING)
        ->and(waActivationTexts())->toHaveCount(0)
        ->and(waNotices($store))->toHaveCount(0);
});

it('reintentos de la notificación no la duplican', function () {
    waOpenWindow();
    $store = waApprovedStore($this);
    waActivate($this, $store);

    $again = app(WorkshopActivationNotifier::class)->notifyIfActivated($store, wasOperable: false);

    expect($again)->toBe(WorkshopActivationNotifier::ALREADY_NOTIFIED)
        ->and(waActivationTexts())->toHaveCount(1)
        ->and(waNotices($store))->toHaveCount(1);
});

it('renovar la suscripción de un taller que ya opera no envía otro aviso; reactivar tras desactivar sí', function () {
    waOpenWindow();
    $store = waApprovedStore($this);
    waActivate($this, $store);

    $this->billing->activate($store, validatedPayment($store, $this->admin), $this->admin); // renovación contigua
    expect(waActivationTexts())->toHaveCount(1);

    $this->stores->deactivate($store->fresh(), $this->admin, 'Pausa');
    $this->stores->enable($store->fresh(), $this->admin);

    expect(waActivationTexts())->toHaveCount(2)
        ->and(waNotices($store))->toHaveCount(2);
});

it('demo concedido (regla de pago activa): avisa que opera en modo demostración', function () {
    waOpenWindow();
    $store = waApprovedStore($this);

    $this->stores->grantDemo($store, $this->admin, 'Piloto');

    expect(waActivationTexts()->sole())->toContain('Vigencia: modo demostración.');
});

it('demo sin la regla de pago y sin suscripción: no opera, no avisa', function () {
    enforcePaymentRule(false);
    waOpenWindow();
    $store = waApprovedStore($this);

    $this->stores->grantDemo($store, $this->admin, 'Piloto');

    expect($store->fresh()->canOperateWorkshop())->toBeFalse()
        ->and(waActivationTexts())->toHaveCount(0);
});

it('taller creado desde el panel (sin responsable de WhatsApp): no se envía nada ni se audita aviso', function () {
    $store = billingStore();

    $this->billing->activate($store, validatedPayment($store, $this->admin), $this->admin, enableStore: true);

    expect($store->fresh()->canOperateWorkshop())->toBeTrue()
        ->and(waNotices($store))->toHaveCount(0);
});
