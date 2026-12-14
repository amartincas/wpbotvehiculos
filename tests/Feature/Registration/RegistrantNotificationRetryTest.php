<?php

use App\Jobs\SendRegistrantNotification;
use App\Models\RegistrantNotification;
use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\User;
use App\Models\WhatsAppSession;
use App\Models\WhatsAppTemplate;
use App\Services\Admin\StoreAdminService;
use App\Services\Billing\SubscriptionService;
use App\Services\Registration\RegistrantNotificationService;
use App\Services\Registration\RegistrantNotifier;
use App\Services\Registration\WorkshopActivationNotifier;
use App\Services\Registration\WorkshopRegistrationService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Billing/helpers.php';

const RN_PHONE = '573001112233';

/*
 * Reintentos del aviso de activación. La cola está falseada: cada intento se
 * ejecuta a mano (como haría el worker) y se comprueba qué jobs se programan.
 */
beforeEach(function () {
    Queue::fake();
    config(['services.whatsapp.graph_version' => 'v20.0']);
    enforcePaymentRule();
    // Respuestas de Meta para /messages, en orden; la última se repite.
    $this->meta = [fn () => Http::response(['messages' => [['id' => 'wamid.out.' . uniqid('', true)]]])];
    Http::fake(['graph.facebook.com/*' => function (HttpRequest $r) {
        $next = count($this->meta) > 1 ? array_shift($this->meta) : $this->meta[0];

        return $next($r);
    }]);

    $this->admin = billingAdmin();
    $this->service = app(RegistrantNotificationService::class);
});

function rnMeta(object $test, Closure ...$responses): void
{
    $test->meta = $responses;
}

function rnOk(): Closure
{
    return fn () => Http::response(['messages' => [['id' => 'wamid.out.' . uniqid('', true)]]]);
}

function rnStatus(int $status, ?array $error = null): Closure
{
    return fn () => Http::response($error === null ? 'Bad Gateway' : ['error' => $error], $status);
}

/** Taller registrado por WhatsApp, aprobado y activado: crea el aviso (sin intentar aún). */
function rnActivatedStore(): Store
{
    $registrations = app(WorkshopRegistrationService::class);
    $draft = $registrations->propose(RN_PHONE, ['workshop_name' => 'AMC Autos', 'city' => 'Cali', 'person_name' => 'Axel Martín']);
    $store = $registrations->confirm(RN_PHONE, $draft['nonce'], 1, 'wamid.c.' . uniqid())->store;
    $admin = User::where('is_super_admin', true)->first();
    $store = app(StoreAdminService::class)->approve($store, $admin);
    app(SubscriptionService::class)->activate($store, validatedPayment($store, $admin), $admin, enableStore: true);

    return $store->fresh();
}

function rnSends(): int
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === RN_PHONE
        && (str_contains($r->data()['text']['body'] ?? '', 'ya está activo') || ($r->data()['type'] ?? null) === 'template'))->count();
}

function rnNotification(): RegistrantNotification
{
    return RegistrantNotification::where('kind', RegistrantNotification::KIND_WORKSHOP_ACTIVATED)->sole();
}

it('la activación crea un único aviso pendiente y programa su envío en la cola', function () {
    WhatsAppSession::touchInbound(RN_PHONE);
    $store = rnActivatedStore();

    $notification = rnNotification();
    expect($notification->status)->toBe(RegistrantNotification::STATUS_PENDING)
        ->and($notification->attempts)->toBe(0)
        ->and($notification->payload['valid_until'])->toStartWith('hasta el ')
        ->and($store->canOperateWorkshop())->toBeTrue();
    Queue::assertPushed(SendRegistrantNotification::class, 1);
});

it('fallo temporal (429): queda pendiente con intento, error y próximo intento; el reintento lo envía una sola vez', function () {
    WhatsAppSession::touchInbound(RN_PHONE);
    rnActivatedStore();
    rnMeta($this, rnStatus(429, ['code' => 130429, 'message' => 'Rate limit']), rnOk());

    $this->service->attempt(rnNotification()->id);

    $notification = rnNotification();
    expect($notification->status)->toBe(RegistrantNotification::STATUS_PENDING)
        ->and($notification->attempts)->toBe(1)
        ->and($notification->last_error)->toContain('HTTP 429')->toContain('130429')
        ->and($notification->next_attempt_at->isFuture())->toBeTrue();
    Queue::assertPushed(SendRegistrantNotification::class, fn ($job) => $job->notificationId === $notification->id && $job->delay !== null);

    // Antes de la hora programada, un job adelantado no envía nada.
    $this->service->attempt($notification->id);
    expect(rnNotification()->attempts)->toBe(1);

    $this->travel(RegistrantNotificationService::BACKOFF[1] + 1)->seconds();
    $this->service->attempt($notification->id);

    $notification = rnNotification();
    expect($notification->status)->toBe(RegistrantNotification::STATUS_SENT)
        ->and($notification->attempts)->toBe(2)
        ->and($notification->outcome)->toBe(RegistrantNotifier::SENT_TEXT)
        ->and($notification->last_error)->toBeNull()
        ->and($notification->sent_at)->not->toBeNull()
        ->and($notification->whatsapp_message_id)->not->toBeNull()
        ->and(rnSends())->toBe(2); // 1 rechazado por Meta + 1 aceptado

    // Ya enviado: un job repetido (o tardío) no vuelve a enviar.
    $this->service->attempt($notification->id);
    expect(rnSends())->toBe(2)
        ->and(StoreAuditEvent::where('action', StoreAuditEvent::STORE_ACTIVATION_NOTIFIED)->sole()->after)
        ->toMatchArray(['status' => 'sent', 'attempts' => 2, 'outcome' => RegistrantNotifier::SENT_TEXT]);
});

it('fallos temporales persistentes: se detiene tras MAX_ATTEMPTS, sin reintentos infinitos, y el taller sigue activo', function () {
    WhatsAppSession::touchInbound(RN_PHONE);
    $store = rnActivatedStore();
    rnMeta($this, rnStatus(500, ['code' => 131000, 'message' => 'Something went wrong', 'is_transient' => true]));
    $id = rnNotification()->id;

    foreach (range(1, RegistrantNotificationService::MAX_ATTEMPTS + 2) as $i) {
        $this->service->attempt($id);
        $this->travel(1)->hours();
    }

    $notification = rnNotification();
    expect($notification->status)->toBe(RegistrantNotification::STATUS_FAILED)
        ->and($notification->attempts)->toBe(RegistrantNotificationService::MAX_ATTEMPTS)
        ->and($notification->last_error)->toContain('Intentos agotados')
        ->and($notification->next_attempt_at)->toBeNull()
        ->and(rnSends())->toBe(RegistrantNotificationService::MAX_ATTEMPTS)
        ->and($store->fresh()->canOperateWorkshop())->toBeTrue();
    // 1 job inicial + (MAX_ATTEMPTS - 1) reintentos programados.
    Queue::assertPushed(SendRegistrantNotification::class, RegistrantNotificationService::MAX_ATTEMPTS);
});

it('rechazo definitivo de Meta (400): no se reintenta', function () {
    WhatsAppSession::touchInbound(RN_PHONE);
    rnActivatedStore();
    rnMeta($this, rnStatus(400, ['code' => 131026, 'message' => 'Undeliverable']));

    $this->service->attempt(rnNotification()->id);

    $notification = rnNotification();
    expect($notification->status)->toBe(RegistrantNotification::STATUS_FAILED)
        ->and($notification->attempts)->toBe(1)
        ->and($notification->last_error)->toContain('Meta rechazó el envío')->toContain('131026');
    Queue::assertPushed(SendRegistrantNotification::class, 1);
});

it('sin respuesta de Meta (timeout) o 5xx sin error de Meta: queda sin confirmar y no se reintenta (evita duplicar)', function (Closure $response) {
    WhatsAppSession::touchInbound(RN_PHONE);
    rnActivatedStore();
    rnMeta($this, $response);

    $this->service->attempt(rnNotification()->id);
    $this->travel(1)->hours();
    $this->service->attempt(rnNotification()->id);

    $notification = rnNotification();
    expect($notification->status)->toBe(RegistrantNotification::STATUS_UNCERTAIN)
        ->and($notification->attempts)->toBe(1)
        ->and($notification->last_error)->toContain('No se reintenta');
    // Un único intento aunque el worker vuelva a llamar (attempts = 1).
    Queue::assertPushed(SendRegistrantNotification::class, 1);
})->with([
    'timeout' => fn () => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
    '502 sin cuerpo de Meta' => fn () => rnStatus(502),
]);

it('fuera de la ventana usa la plantilla en cada intento; sin plantilla falla sin reintentar', function () {
    WhatsAppTemplate::create([
        'name' => 'taller_activado', 'body_preview' => WorkshopActivationNotifier::SUGGESTED_BODY, 'language' => 'es_CO',
        'type' => 'utility', 'purpose' => WhatsAppTemplate::PURPOSE_WORKSHOP_ACTIVATED, 'meta_status' => WhatsAppTemplate::META_APPROVED,
        'parameters_map' => ['1' => 'person_name', '2' => 'store_name', '3' => 'valid_until'],
    ]);
    rnActivatedStore();
    rnMeta($this, rnStatus(429, ['code' => 130429]), rnOk());
    $id = rnNotification()->id;

    $this->service->attempt($id);
    $this->travel(2)->minutes();
    $this->service->attempt($id);

    $templates = Http::recorded(fn (HttpRequest $r) => ($r->data()['type'] ?? null) === 'template');
    expect($templates)->toHaveCount(2)
        ->and(Http::recorded(fn (HttpRequest $r) => ($r->data()['type'] ?? null) === 'text' && ($r->data()['to'] ?? null) === RN_PHONE))->toHaveCount(0)
        ->and(rnNotification()->outcome)->toBe(RegistrantNotifier::SENT_TEMPLATE);
});

it('dos workers con el mismo aviso: solo uno lo toma (estado sending no se reenvía)', function () {
    WhatsAppSession::touchInbound(RN_PHONE);
    rnActivatedStore();
    $notification = rnNotification();
    $notification->forceFill(['status' => RegistrantNotification::STATUS_SENDING])->save();

    $this->service->attempt($notification->id);

    expect(rnSends())->toBe(0)->and(rnNotification()->attempts)->toBe(0);
});

it('la misma activación no crea un segundo aviso aunque se vuelva a pedir', function () {
    WhatsAppSession::touchInbound(RN_PHONE);
    $store = rnActivatedStore();

    $again = app(WorkshopActivationNotifier::class)->notifyIfActivated($store, wasOperable: false);

    expect($again)->toBe(WorkshopActivationNotifier::ALREADY_NOTIFIED)
        ->and(RegistrantNotification::count())->toBe(1);
    Queue::assertPushed(SendRegistrantNotification::class, 1);
});
