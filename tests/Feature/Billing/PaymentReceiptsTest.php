<?php

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\PaymentReceipt;
use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\StoreManager;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Admin\AdminActionException;
use App\Services\Admin\ProtectedWriteException;
use App\Services\Admin\StoreAdminService;
use App\Services\Billing\PaymentReceiptIntake;
use App\Services\Billing\PaymentReceiptService;
use App\Services\Billing\SubscriptionService;
use App\Services\Registration\WorkshopRegistrationService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/helpers.php';

const PR_PHONE = '573001234567';
const PR_OTHER = '573007654321';
const PR_ADMIN_WA = '573008880001';

/** PNG 1x1 real (el tipo se detecta por el contenido). */
const PR_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    config(['services.whatsapp.graph_version' => 'v20.0']);
    enforcePaymentRule();
    $this->media = base64_decode(PR_PNG);
    $this->mediaType = 'image/png';
    Http::fake([
        'lookaside.fbsbx.com/*' => fn () => Http::response($this->media, 200, ['Content-Type' => $this->mediaType]),
        'graph.facebook.com/*' => fn (HttpRequest $r) => str_contains($r->url(), '/messages')
            ? (($this->sendFails ?? false)
                ? Http::response(['error' => ['code' => 131026]], 400)
                : Http::response(['messages' => [['id' => 'wamid.out.' . uniqid('', true)]]]))
            : Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1']),
    ]);

    $this->admin = User::factory()->create(['is_super_admin' => true, 'whatsapp' => PR_ADMIN_WA]);
    $this->registrations = app(WorkshopRegistrationService::class);
    $this->billing = app(SubscriptionService::class);
});

function prRegister(string $phone = PR_PHONE, string $name = 'AMC Autos'): Store
{
    $registrations = app(WorkshopRegistrationService::class);
    $draft = $registrations->propose($phone, ['workshop_name' => $name, 'city' => 'Cali', 'person_name' => 'Axel Martín']);

    return $registrations->confirm($phone, $draft['nonce'], 1, 'wamid.c.' . uniqid())->store;
}

function prSend(string $phone, string $type = 'image', ?string $mime = 'image/png', ?string $wamid = null): void
{
    app()->call([new ProcessWhatsAppMessage($phone, null, $wamid ?? 'wamid.in.' . uniqid('', true), $type, 'media-' . uniqid(), null, $mime), 'handle']);
}

function prRepliesTo(string $phone): Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === $phone && ($r->data()['type'] ?? null) === 'text')
        ->map(fn ($p) => $p[0]->data()['text']['body'])->values();
}

function prDownloads(): int
{
    return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'lookaside.fbsbx.com'))->count();
}

describe('recepción por WhatsApp', function () {
    it('el responsable de un taller en registro envía una imagen: queda como comprobante pendiente de SU taller, sin pago ni activación', function () {
        $store = prRegister();

        prSend(PR_PHONE);

        $receipt = PaymentReceipt::sole();
        expect($receipt->store_id)->toBe($store->id)
            ->and($receipt->contact_id)->toBe($store->registered_by_contact_id)
            ->and($receipt->sender_phone)->toBe(PR_PHONE)
            ->and($receipt->status)->toBe(PaymentReceipt::STATUS_PENDING)
            ->and($receipt->mime_type)->toBe('image/png')
            ->and(Storage::disk('local')->get($receipt->path))->toBe($this->media)
            ->and(SubscriptionPayment::count())->toBe(0)
            ->and($store->fresh()->canOperateWorkshop())->toBeFalse()
            ->and(prRepliesTo(PR_PHONE)->last())->toContain('Recibimos tu comprobante de pago para el taller «AMC Autos»')
            ->and(prRepliesTo(PR_ADMIN_WA)->last())->toContain("Comprobante #{$receipt->id}");

        $event = StoreAuditEvent::where('action', StoreAuditEvent::RECEIPT_RECEIVED)->sole();
        expect($event->store_id)->toBe($store->id)
            ->and($event->subject_id)->toBe($receipt->id)
            ->and($event->source)->toBe(StoreAuditEvent::SOURCE_WHATSAPP_REGISTRATION);
    });

    it('PDF también se acepta', function () {
        prRegister();
        $this->media = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
        $this->mediaType = 'application/pdf';

        prSend(PR_PHONE, 'document', 'application/pdf');

        expect(PaymentReceipt::sole()->media_type)->toBe('document');
    });

    it('un número sin taller en registro no asocia nada (ni descarga ni respuesta); tampoco el encargado de un taller ajeno', function () {
        prRegister();
        $active = billingStore(Store::STATUS_ACTIVE);
        StoreManager::create(['store_id' => $active->id, 'phone' => PR_OTHER, 'name' => 'Otro']);

        prSend(PR_OTHER);
        prSend('573009990000');

        expect(PaymentReceipt::count())->toBe(0)
            ->and(prDownloads())->toBe(0)
            ->and(prRepliesTo(PR_OTHER))->toHaveCount(0);
    });

    it('un taller rechazado ya no recibe comprobantes (su historial se conserva)', function () {
        $store = prRegister();
        prSend(PR_PHONE);
        app(StoreAdminService::class)->reject($store, $this->admin, 'Datos falsos');

        prSend(PR_PHONE);

        expect(PaymentReceipt::count())->toBe(1)
            ->and(PaymentReceipt::sole()->store_id)->toBe($store->id);
    });

    it('el mismo mensaje (WAMID) dos veces no duplica el comprobante', function () {
        prRegister();

        prSend(PR_PHONE, wamid: 'wamid.repetido');
        prSend(PR_PHONE, wamid: 'wamid.repetido');

        expect(PaymentReceipt::count())->toBe(1)
            ->and(prDownloads())->toBe(1);
    });

    it('tipo declarado no admitido: responde sin descargar', function () {
        prRegister();

        prSend(PR_PHONE, 'document', 'application/vnd.ms-excel');

        expect(PaymentReceipt::count())->toBe(0)
            ->and(prDownloads())->toBe(0)
            ->and(prRepliesTo(PR_PHONE)->last())->toBe(PaymentReceiptIntake::REPLIES[PaymentReceiptIntake::UNSUPPORTED]);
    });

    it('el contenido real no es imagen ni PDF (aunque se declare JPG): se descarta el archivo', function () {
        prRegister();
        $this->media = '<?php echo "no soy una imagen";';
        $this->mediaType = 'image/jpeg';

        prSend(PR_PHONE, 'image', 'image/jpeg');

        expect(PaymentReceipt::count())->toBe(0)
            ->and(Storage::disk('local')->allFiles(PaymentReceiptService::DIRECTORY))->toBe([])
            ->and(prRepliesTo(PR_PHONE)->last())->toBe(PaymentReceiptIntake::REPLIES[PaymentReceiptIntake::UNSUPPORTED]);
    });

    it('con el máximo de comprobantes pendientes pide esperar la revisión', function () {
        prRegister();
        foreach (range(1, PaymentReceiptService::MAX_PENDING_PER_STORE) as $i) {
            prSend(PR_PHONE);
        }

        prSend(PR_PHONE);

        expect(PaymentReceipt::count())->toBe(PaymentReceiptService::MAX_PENDING_PER_STORE)
            ->and(prRepliesTo(PR_PHONE)->last())->toBe(PaymentReceiptIntake::REPLIES[PaymentReceiptIntake::LIMIT_REACHED]);
    });

    it('dos talleres en trámite del mismo número: no adivina, no guarda y avisa', function () {
        $first = prRegister();
        app(StoreAdminService::class)->approve($first, $this->admin); // aprobado, aún pendiente
        prRegister(name: 'AMC Autos Norte');

        prSend(PR_PHONE);

        expect(PaymentReceipt::count())->toBe(0)
            ->and(prRepliesTo(PR_PHONE)->last())->toBe(PaymentReceiptIntake::REPLIES[PaymentReceiptIntake::AMBIGUOUS]);
    });
});

describe('revisión administrativa', function () {
    it('registrar el pago desde el comprobante lo vincula; el pago queda recibido y NO habilita hasta validar y activar', function () {
        $store = app(StoreAdminService::class)->approve(prRegister(), $this->admin);
        prSend(PR_PHONE);
        $receipt = PaymentReceipt::sole();

        $payment = recordPayment($store, $this->admin, ['receipt_id' => $receipt->id]);

        expect($receipt->fresh()->status)->toBe(PaymentReceipt::STATUS_LINKED)
            ->and($receipt->fresh()->subscription_payment_id)->toBe($payment->id)
            ->and($receipt->fresh()->reviewed_by_user_id)->toBe($this->admin->id)
            ->and($payment->status)->toBe(SubscriptionPayment::STATUS_RECEIVED)
            ->and($payment->receipt->id)->toBe($receipt->id)
            ->and(StoreAuditEvent::where('action', StoreAuditEvent::PAYMENT_RECORDED)->sole()->after['receipt_id'])->toBe($receipt->id)
            ->and($store->fresh()->canOperateWorkshop())->toBeFalse();

        expect(fn () => $this->billing->activate($store, $payment, $this->admin, true))
            ->toThrow(AdminActionException::class);

        $this->billing->validatePayment($payment, $this->admin, 'Extracto revisado');
        $this->billing->activate($store, $payment->fresh(), $this->admin, true);

        expect($store->fresh()->status)->toBe(Store::STATUS_ACTIVE)
            ->and($store->fresh()->canOperateWorkshop())->toBeTrue();
    });

    it('un comprobante de OTRO taller no se puede usar; uno ya vinculado tampoco', function () {
        $mine = app(StoreAdminService::class)->approve(prRegister(), $this->admin);
        prSend(PR_PHONE);
        $receipt = PaymentReceipt::sole();
        $other = billingStore();

        expect(fn () => recordPayment($other, $this->admin, ['receipt_id' => $receipt->id]))
            ->toThrow(AdminActionException::class, 'no pertenece a este taller');
        expect(SubscriptionPayment::count())->toBe(0);

        recordPayment($mine, $this->admin, ['receipt_id' => $receipt->id]);

        expect(fn () => recordPayment($mine, $this->admin, ['receipt_id' => $receipt->id]))
            ->toThrow(AdminActionException::class, 'ya fue revisado');
        expect(SubscriptionPayment::count())->toBe(1);
    });

    it('rechazar un comprobante exige motivo, queda auditado y es definitivo', function () {
        prRegister();
        prSend(PR_PHONE);
        $receipt = PaymentReceipt::sole();
        $service = app(PaymentReceiptService::class);

        expect(fn () => $service->reject($receipt, $this->admin, ' '))->toThrow(AdminActionException::class);

        $service->reject($receipt, $this->admin, 'Ilegible');

        $event = StoreAuditEvent::where('action', StoreAuditEvent::RECEIPT_REJECTED)->sole();
        expect($receipt->fresh()->status)->toBe(PaymentReceipt::STATUS_REJECTED)
            ->and($receipt->fresh()->rejection_reason)->toBe('Ilegible')
            ->and($event->user_id)->toBe($this->admin->id)
            ->and($event->reason)->toBe('Ilegible');

        expect(fn () => $service->reject($receipt->fresh(), $this->admin, 'Otra vez'))->toThrow(AdminActionException::class);
    });

    it('el comprobante es inmutable y no se borra fuera de los servicios', function () {
        prRegister();
        prSend(PR_PHONE);
        $receipt = PaymentReceipt::sole();

        expect(fn () => $receipt->forceFill(['status' => PaymentReceipt::STATUS_LINKED])->save())->toThrow(ProtectedWriteException::class)
            ->and(fn () => $receipt->delete())->toThrow(ProtectedWriteException::class)
            ->and(fn () => \App\Services\Admin\AuditedWrite::run(\App\Services\Admin\AuditedWrite::PAYMENT,
                fn () => $receipt->forceFill(['path' => 'otro.png', 'status' => PaymentReceipt::STATUS_REJECTED])->save()))
            ->toThrow(ProtectedWriteException::class);
    });
});

describe('archivo del comprobante', function () {
    it('solo un superadmin lo ve, en línea y sin caché', function () {
        prRegister();
        prSend(PR_PHONE);
        $receipt = PaymentReceipt::sole();
        $url = route('payment-receipts.file', $receipt);

        $this->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['is_super_admin' => false]))->get($url)->assertForbidden();

        $response = $this->actingAs($this->admin)->get($url);
        $response->assertOk();
        expect($response->headers->get('Content-Type'))->toBe('image/png')
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    });
});

describe('aviso de comprobante rechazado', function () {
    beforeEach(function () {
        Queue::fake()->except([\App\Jobs\SendRegistrantNotification::class]);
    });

    function prRejectionNotice(): \App\Models\RegistrantNotification
    {
        return \App\Models\RegistrantNotification::where('kind', \App\Models\RegistrantNotification::KIND_RECEIPT_REJECTED)->sole();
    }

    it('con la ventana abierta avisa al responsable con el motivo, una sola vez, y lo audita', function () {
        prRegister();
        \App\Models\WhatsAppSession::touchInbound(PR_PHONE); // el webhook abre la ventana de 24 h
        prSend(PR_PHONE);
        $receipt = PaymentReceipt::sole();

        app(PaymentReceiptService::class)->reject($receipt, $this->admin, 'El valor no coincide con la suscripción');

        $text = prRepliesTo(PR_PHONE)->last();
        expect($text)->toContain('no fue aceptado')
            ->and($text)->toContain('Motivo: El valor no coincide con la suscripción')
            ->and($text)->toContain('Puedes enviar un nuevo comprobante')
            ->and(prRejectionNotice()->status)->toBe(\App\Models\RegistrantNotification::STATUS_SENT)
            ->and($receipt->fresh()->status)->toBe(PaymentReceipt::STATUS_REJECTED);

        $event = StoreAuditEvent::where('action', StoreAuditEvent::RECEIPT_REJECTION_NOTIFIED)->sole();
        expect($event->subject_type)->toBe(StoreAuditEvent::SUBJECT_RECEIPT)
            ->and($event->subject_id)->toBe($receipt->id)
            ->and($event->after['outcome'])->toBe(\App\Services\Registration\RegistrantNotifier::SENT_TEXT);

        // Pedirlo otra vez (reintento, doble clic) no crea otro aviso.
        expect(app(\App\Services\Registration\RegistrantNotificationService::class)->queueReceiptRejected($receipt->fresh()))->toBeNull()
            ->and(\App\Models\RegistrantNotification::count())->toBe(1)
            ->and(prRepliesTo(PR_PHONE)->filter(fn ($t) => str_contains($t, 'no fue aceptado')))->toHaveCount(1);
    });

    it('fuera de la ventana usa la plantilla Utility con el motivo en una sola línea', function () {
        prRegister();
        prSend(PR_PHONE); // sin webhook: la ventana de 24 h está cerrada
        \App\Models\WhatsAppTemplate::create([
            'name' => 'comprobante_rechazado', 'body_preview' => \App\Services\Registration\RegistrantNotificationService::RECEIPT_REJECTED_SUGGESTED_BODY,
            'language' => 'es_CO', 'type' => 'utility', 'purpose' => \App\Models\WhatsAppTemplate::PURPOSE_RECEIPT_REJECTED,
            'meta_status' => \App\Models\WhatsAppTemplate::META_APPROVED,
            'parameters_map' => ['1' => 'person_name', '2' => 'receipt_date', '3' => 'store_name', '4' => 'reason'],
        ]);

        app(PaymentReceiptService::class)->reject(PaymentReceipt::sole(), $this->admin, "Ilegible.\n\nEnvía   una foto nítida");

        $template = Http::recorded(fn (HttpRequest $r) => ($r->data()['type'] ?? null) === 'template')->sole()[0]->data();
        $params = array_column($template['template']['components'][0]['parameters'], 'text');
        expect($template['to'])->toBe(PR_PHONE)
            ->and($params[0])->toBe('Axel Martín')
            ->and($params[2])->toBe('AMC Autos')
            ->and($params[3])->toBe('Ilegible. Envía una foto nítida')
            ->and(prRejectionNotice()->outcome)->toBe(\App\Services\Registration\RegistrantNotifier::SENT_TEMPLATE);
    });

    it('sin ventana ni plantilla, o si Meta falla: el rechazo se mantiene y el aviso queda registrado como no enviado', function (bool $metaFails) {
        prRegister();
        prSend(PR_PHONE);
        $receipt = PaymentReceipt::sole();

        if ($metaFails) {
            \App\Models\WhatsAppSession::touchInbound(PR_PHONE);
            $this->sendFails = true;
        }

        app(PaymentReceiptService::class)->reject($receipt, $this->admin, 'Ilegible');

        expect($receipt->fresh()->status)->toBe(PaymentReceipt::STATUS_REJECTED)
            ->and(prRejectionNotice()->status)->toBe(\App\Models\RegistrantNotification::STATUS_FAILED)
            ->and(prRejectionNotice()->last_error)->not->toBeNull();
    })->with(['sin ventana ni plantilla' => false, 'Meta rechaza' => true]);

    it('el motivo largo se rechaza en el backend (se envía por WhatsApp) y no se crea aviso', function () {
        prRegister();
        prSend(PR_PHONE);
        $receipt = PaymentReceipt::sole();

        expect(fn () => app(PaymentReceiptService::class)->reject($receipt, $this->admin, str_repeat('a', PaymentReceiptService::MAX_REJECTION_REASON + 1)))
            ->toThrow(AdminActionException::class);
        expect($receipt->fresh()->isPending())->toBeTrue()
            ->and(\App\Models\RegistrantNotification::count())->toBe(0);
    });

    it('el responsable no puede rechazar ni modificar comprobantes por WhatsApp: sus herramientas solo proponen o muestran el registro', function () {
        $tools = new \App\Services\AI\Tools\GuestTools(PR_PHONE, app(WorkshopRegistrationService::class), app(\App\Services\Registration\RegistrationButtonHandler::class));

        expect(array_column(array_column($tools->definitions(), 'function'), 'name'))
            ->toBe([\App\Services\AI\Tools\GuestTools::PROPOSE_REGISTRATION, \App\Services\AI\Tools\GuestTools::SHOW_REGISTRATION, \App\Services\AI\Tools\GuestTools::PROPOSE_OWNER_REGISTRATION]);
    });
});

describe('seguridad del archivo del comprobante', function () {
    it('la autorización se comprueba en cada descarga', function () {
        prRegister();
        prSend(PR_PHONE);
        $url = route('payment-receipts.file', PaymentReceipt::sole());

        $this->actingAs($this->admin)->get($url)->assertOk();
        $this->admin->forceFill(['is_super_admin' => false])->save();
        $this->actingAs($this->admin->fresh())->get($url)->assertForbidden();
    });

    it('PDF se descarga (no se interpreta en el panel) y lleva CSP restrictiva', function () {
        prRegister();
        $this->media = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
        $this->mediaType = 'application/pdf';
        prSend(PR_PHONE, 'document', 'application/pdf');

        $response = $this->actingAs($this->admin)->get(route('payment-receipts.file', PaymentReceipt::sole()));

        $response->assertOk();
        expect($response->headers->get('Content-Disposition'))->toStartWith('attachment')
            ->and($response->headers->get('Content-Security-Policy'))->toContain("default-src 'none'");
    });

    it('una ruta manipulada en la base de datos no sirve archivos fuera del directorio de comprobantes', function () {
        prRegister();
        prSend(PR_PHONE);
        $receipt = PaymentReceipt::sole();
        Storage::disk('local')->put('secreto.txt', 'no');
        \Illuminate\Support\Facades\DB::table('payment_receipts')->where('id', $receipt->id)->update(['path' => 'payment_receipts/../secreto.txt']);

        $this->actingAs($this->admin)->get(route('payment-receipts.file', $receipt))->assertNotFound();
    });

    it('los comprobantes no tienen URL pública: el disco privado solo sirve URLs firmadas', function () {
        prRegister();
        prSend(PR_PHONE);

        $this->get('/storage/' . PaymentReceipt::sole()->path)->assertForbidden();
    });

    it('un id de medio con separadores no se descarga ni se guarda', function () {
        prRegister();

        app()->call([new ProcessWhatsAppMessage(PR_PHONE, null, 'wamid.in.bad', 'image', '../../.env', null, 'image/png'), 'handle']);

        expect(prDownloads())->toBe(0)
            ->and(Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '.env')))->toHaveCount(0)
            ->and(PaymentReceipt::count())->toBe(0)
            ->and(prRepliesTo(PR_PHONE)->last())->toBe(PaymentReceiptIntake::REPLIES[PaymentReceiptIntake::DOWNLOAD_FAILED]);
    });

    it('el archivo se guarda con la extensión de su tipo REAL, no la declarada', function () {
        prRegister();
        $this->media = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
        $this->mediaType = 'image/jpeg'; // Meta declara JPG, el contenido es PDF

        prSend(PR_PHONE, 'image', 'image/jpeg');

        $receipt = PaymentReceipt::sole();
        expect($receipt->mime_type)->toBe('application/pdf')
            ->and($receipt->path)->toEndWith('.pdf')
            ->and(Storage::disk('local')->allFiles(PaymentReceiptService::DIRECTORY))->toBe([$receipt->path]);
    });
});
