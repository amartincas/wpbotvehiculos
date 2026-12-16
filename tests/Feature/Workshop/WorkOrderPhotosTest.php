<?php

/*
 * Fotografías de órdenes de trabajo por WhatsApp.
 *
 * Recepción del personal del taller (sin IA), separación de comprobantes de
 * pago, almacenamiento privado validado, identificación de la placa por el
 * backend, asociación SOLO con botón (una, varias o ninguna orden abierta),
 * cualquier gestor del taller, reenvío desde el almacenamiento privado,
 * rechazos (otro taller, gestor desactivado, otra placa, orden finalizada),
 * duplicados del webhook, fallos, vencimiento, retiro y exclusión del
 * informe. Meta y la IA están falseados (Http::fake / ScriptedAIProvider).
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\PaymentReceipt;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WorkOrder;
use App\Models\WorkOrderPhoto;
use App\Models\WorkOrderPhotoEvent;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\AI\Tools\WorkshopTools;
use App\Services\Registration\WorkshopRegistrationService;
use App\Services\Workshop\ReportAuthorizationEvidence;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderLifecycleHandler;
use App\Services\Workshop\WorkOrderPhotoService;
use App\Services\Workshop\WorkOrderReportService;
use App\Services\Workshop\WorkOrderService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ScriptedAIProvider;

const PH_MECHANIC = '573104444441';
const PH_MECHANIC_2 = '573104444442';
const PH_FOREIGN = '573104444443';
const PH_CUSTOMER = '573004445566';
const PH_REGISTRANT = '573004447788';

/** PNG 1x1 real (el tipo se detecta por el contenido). */
const PH_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

beforeEach(function () {
    Storage::fake('local');
    config(['services.whatsapp.graph_version' => 'v20.0', 'ai.agent.primary.api_key' => 'sk-test']);
    approvedReportTemplate();

    $this->media = base64_decode(PH_PNG);
    $this->mediaType = 'image/png';
    $this->downloadFails = false;
    $this->uploadFails = false;

    Http::fake(function (HttpRequest $r) {
        $url = $r->url();
        $path = (string) parse_url($url, PHP_URL_PATH);

        return match (true) {
            str_contains($url, 'lookaside.fbsbx.com') => $this->downloadFails
                ? Http::response('', 500)
                : Http::response($this->media, 200, ['Content-Type' => $this->mediaType]),
            str_ends_with($path, '/messages') => Http::response(['messages' => [['id' => 'wamid.ph.' . uniqid('', true)]]]),
            str_ends_with($path, '/media') => $this->uploadFails
                ? Http::response(['error' => ['code' => 100, 'message' => 'x']], 400)
                : Http::response(['id' => 'upload' . uniqid()]),
            default => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1']),
        };
    });

    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller Fotos']);
    $this->otherStore = Store::factory()->subscribed()->create(['name' => 'Taller Ajeno']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => PH_MECHANIC, 'name' => 'Luis']);
    $this->mechanic2 = StoreManager::create(['store_id' => $this->store->id, 'phone' => PH_MECHANIC_2, 'name' => 'Ana']);
    $this->foreign = StoreManager::create(['store_id' => $this->otherStore->id, 'phone' => PH_FOREIGN, 'name' => 'Otro']);
    $this->actor = WorkOrderActor::whatsapp($this->mechanic);
    $this->orders = app(WorkOrderService::class);
});

function phOpen(string $plate = 'ABC123', array $overrides = [], ?WorkOrderActor $actor = null, ?ReportAuthorizationEvidence $evidence = null): WorkOrder
{
    return test()->orders->register($actor ?? test()->actor, ['plate' => $plate, 'services' => [['description' => 'Frenos', 'cost' => 50000]], ...$overrides], $evidence)->order;
}

function phSend(string $phone, ?string $caption = null, ?string $wamid = null, string $type = 'image', ?string $mime = 'image/png'): void
{
    app()->call([new ProcessWhatsAppMessage($phone, $caption, $wamid ?? 'wamid.in.' . uniqid('', true), $type, 'mid' . uniqid(), null, $mime), 'handle']);
}

function phPress(string $phone, string $replyId): void
{
    app()->call([new ProcessWhatsAppMessage($phone, null, 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

function phText(string $phone, string $text): void
{
    app()->call([new ProcessWhatsAppMessage($phone, $text, 'wamid.' . uniqid('', true)), 'handle']);
}

/** Mensajes enviados a $phone (payload JSON de Meta). */
function phSent(string $phone): Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/messages') && ($r->data()['to'] ?? null) === $phone)
        ->map(fn ($p) => $p[0]->data())->values();
}

/** Último texto visible enviado a $phone (texto o cuerpo interactivo). */
function phLastText(string $phone): string
{
    $last = phSent($phone)->reject(fn ($m) => $m['type'] === 'image')->last();

    return $last['type'] === 'interactive' ? $last['interactive']['body']['text'] : $last['text']['body'];
}

function phTexts(string $phone): Illuminate\Support\Collection
{
    return phSent($phone)->map(fn ($m) => match ($m['type']) {
        'interactive' => $m['interactive']['body']['text'],
        'text' => $m['text']['body'],
        default => '[' . $m['type'] . ']',
    });
}

/** Ids de los botones o filas del último mensaje interactivo enviado a $phone. */
function phOptions(string $phone): array
{
    $interactive = phSent($phone)->where('type', 'interactive')->last()['interactive'] ?? null;

    if (!$interactive) {
        return [];
    }

    return $interactive['type'] === 'list'
        ? array_column($interactive['action']['sections'][0]['rows'], 'id')
        : array_column(array_column($interactive['action']['buttons'], 'reply'), 'id');
}

function phDownloads(): int
{
    return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'lookaside.fbsbx.com'))->count();
}

function phUploads(): int
{
    return Http::recorded(fn (HttpRequest $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/media'))->count();
}

// ── Recepción y enrutamiento ─────────────────────────────────────────────

it('una imagen de un gestor sin comprobantes pendientes se guarda como foto pendiente privada (con su texto) y propone la única orden abierta', function () {
    $order = phOpen();

    phSend(PH_MECHANIC, 'abc-123 pastillas gastadas', 'wamid.foto.1');

    $photo = WorkOrderPhoto::sole();
    expect($photo->only(['store_id', 'status', 'plate', 'sender_phone', 'sender_store_manager_id', 'wamid', 'caption', 'mime_type', 'work_order_id']))->toBe([
        'store_id' => $this->store->id, 'status' => WorkOrderPhoto::STATUS_PENDING, 'plate' => 'ABC123', 'sender_phone' => PH_MECHANIC,
        'sender_store_manager_id' => $this->mechanic->id, 'wamid' => 'wamid.foto.1', 'caption' => 'abc-123 pastillas gastadas', 'mime_type' => 'image/png', 'work_order_id' => null,
    ])
        ->and($photo->path)->toStartWith("work_order_photos/{$this->store->id}/")
        ->and(Storage::disk('local')->get($photo->path))->toBe($this->media)
        ->and($photo->events->pluck('action')->all())->toBe([WorkOrderPhotoEvent::RECEIVED])
        ->and(PaymentReceipt::count())->toBe(0)
        ->and(phOptions(PH_MECHANIC))->toBe(["wop:a:{$photo->id}:{$order->id}:b", "wop:k:{$photo->id}"])
        ->and(phLastText(PH_MECHANIC))->toContain("Orden #{$order->id}")->toContain('¿Asocio la foto a esa orden?');
});

it('regresión: el responsable de un taller en registro (sin taller operable) sigue enviando comprobantes como antes', function () {
    $registrations = app(WorkshopRegistrationService::class);
    $draft = $registrations->propose(PH_REGISTRANT, ['workshop_name' => 'Nuevo Taller', 'city' => 'Cali', 'person_name' => 'Pedro']);
    $store = $registrations->confirm(PH_REGISTRANT, $draft['nonce'], 1, 'wamid.c.' . uniqid())->store;

    phSend(PH_REGISTRANT, 'pago');

    expect(PaymentReceipt::sole()->store_id)->toBe($store->id)
        ->and(WorkOrderPhoto::count())->toBe(0)
        ->and(phLastText(PH_REGISTRANT))->toContain('Recibimos tu comprobante de pago');
});

it('un número sin taller ni registro: la imagen se sigue ignorando como antes (sin descarga ni foto)', function () {
    phSend('573009990000');

    expect(WorkOrderPhoto::count())->toBe(0)->and(PaymentReceipt::count())->toBe(0)->and(phDownloads())->toBe(0);
});

it('un gestor que también tiene un taller en registro elige con botones si es comprobante o foto', function () {
    phOpen();
    $registrations = app(WorkshopRegistrationService::class);
    $draft = $registrations->propose(PH_MECHANIC, ['workshop_name' => 'Sucursal', 'city' => 'Cali', 'person_name' => 'Luis']);
    $registrations->confirm(PH_MECHANIC, $draft['nonce'], 1, 'wamid.c.' . uniqid());

    phSend(PH_MECHANIC, 'ABC123', 'wamid.dual.1');
    [$receipt, $photo] = phOptions(PH_MECHANIC);

    expect($receipt)->toEndWith(':r')->and($photo)->toEndWith(':p')
        ->and(phDownloads())->toBe(0)
        ->and(WorkOrderPhoto::count() + PaymentReceipt::count())->toBe(0);

    phPress(PH_MECHANIC, $photo);
    expect(WorkOrderPhoto::sole()->only(['plate', 'wamid']))->toBe(['plate' => 'ABC123', 'wamid' => 'wamid.dual.1'])
        ->and(PaymentReceipt::count())->toBe(0);

    // La misma elección no se puede usar dos veces.
    phPress(PH_MECHANIC, $receipt);
    expect(PaymentReceipt::count())->toBe(0)->and(phLastText(PH_MECHANIC))->toContain('ya se procesó');

    phSend(PH_MECHANIC, null, 'wamid.dual.2');
    phPress(PH_MECHANIC, phOptions(PH_MECHANIC)[0]);
    expect(PaymentReceipt::sole()->wamid)->toBe('wamid.dual.2')->and(WorkOrderPhoto::count())->toBe(1);
});

it('un PDF del personal no se guarda en silencio: se explica que solo se guardan fotos', function () {
    phSend(PH_MECHANIC, null, null, 'document', 'application/pdf');

    expect(WorkOrderPhoto::count())->toBe(0)
        ->and(phDownloads())->toBe(0)
        ->and(phLastText(PH_MECHANIC))->toContain('solo puedo guardar fotos JPG, PNG o WEBP');
});

// ── Una, varias o ninguna orden abierta ─────────────────────────────────

it('con varias órdenes abiertas de la placa envía la lista para elegir y no asocia ninguna', function () {
    $a = phOpen();
    $b = phOpen(actor: WorkOrderActor::whatsapp($this->mechanic2));

    phSend(PH_MECHANIC, 'ABC123');
    $photo = WorkOrderPhoto::sole();

    expect(phOptions(PH_MECHANIC))->toBe(["wop:a:{$photo->id}:{$a->id}:b", "wop:a:{$photo->id}:{$b->id}:b", "wop:k:{$photo->id}"])
        ->and(phLastText(PH_MECHANIC))->toContain('Hay 2 órdenes abiertas de ABC123')
        ->and($photo->fresh()->status)->toBe(WorkOrderPhoto::STATUS_PENDING);
});

it('sin órdenes abiertas de la placa la foto queda pendiente y se explica cómo asociarla después', function () {
    finalizeOrder(phOpen());

    phSend(PH_MECHANIC, 'ABC123');

    expect(WorkOrderPhoto::sole()->status)->toBe(WorkOrderPhoto::STATUS_PENDING)
        ->and(phLastText(PH_MECHANIC))->toContain('No hay órdenes abiertas de ABC123')->toContain('quedó pendiente hasta el')->toContain('«fotos pendientes»')
        ->and(phOptions(PH_MECHANIC))->toBe([]);
});

it('sin placa en el texto pide elegir el vehículo entre los que tienen órdenes abiertas; luego propone su orden', function () {
    $order = phOpen('XYZ789');
    phOpen('ABC123');

    phSend(PH_MECHANIC, 'mire este golpe');
    $photo = WorkOrderPhoto::sole();
    $options = phOptions(PH_MECHANIC);

    expect($photo->plate)->toBeNull()
        ->and(phLastText(PH_MECHANIC))->toContain('No encontré la placa')
        ->and($options)->toHaveCount(3)
        ->and(end($options))->toBe("wop:k:{$photo->id}");

    phPress(PH_MECHANIC, "wop:v:{$photo->id}:{$order->vehicle_id}:b");

    expect($photo->fresh()->plate)->toBe('XYZ789')
        ->and($photo->events()->pluck('action')->all())->toBe([WorkOrderPhotoEvent::RECEIVED, WorkOrderPhotoEvent::PLATE_SET])
        ->and(phOptions(PH_MECHANIC)[0])->toBe("wop:a:{$photo->id}:{$order->id}:b");
});

it('un texto con dos placas no elige ninguna (pide el vehículo)', function () {
    phOpen('ABC123');
    phOpen('XYZ789');

    phSend(PH_MECHANIC, 'ABC123 o XYZ789');

    expect(WorkOrderPhoto::sole()->plate)->toBeNull()->and(phLastText(PH_MECHANIC))->toContain('varias placas');
});

it('varias fotos seguidas del mismo gestor forman un envío: el último botón asocia todas con una sola acción', function () {
    $order = phOpen();

    phSend(PH_MECHANIC, 'ABC123');
    phSend(PH_MECHANIC);
    phSend(PH_MECHANIC);
    [$first, $second, $third] = WorkOrderPhoto::orderBy('id')->get()->all();

    expect([$second->plate, $third->plate])->toBe(['ABC123', 'ABC123'])
        ->and($third->batch_id)->toBe($first->id)
        ->and(phLastText(PH_MECHANIC))->toContain("3 fotos (#{$first->id}, #{$second->id} y #{$third->id})");

    phPress(PH_MECHANIC, "wop:a:{$third->id}:{$order->id}:b");

    expect(WorkOrderPhoto::where('work_order_id', $order->id)->where('status', WorkOrderPhoto::STATUS_ATTACHED)->count())->toBe(3)
        ->and(phLastText(PH_MECHANIC))->toContain("3 fotos asociadas a la Orden #{$order->id}");
});

// ── Asociación explícita ────────────────────────────────────────────────

it('la asociación solo ocurre al pulsar el botón y queda trazada; no cambia la revisión de la orden', function () {
    $order = phOpen();
    phSend(PH_MECHANIC, 'ABC123');
    $photo = WorkOrderPhoto::sole();

    expect($photo->status)->toBe(WorkOrderPhoto::STATUS_PENDING);

    phPress(PH_MECHANIC, "wop:a:{$photo->id}:{$order->id}:b");
    $photo->refresh();

    expect($photo->only(['status', 'work_order_id', 'attached_by_store_manager_id']))->toBe(['status' => WorkOrderPhoto::STATUS_ATTACHED, 'work_order_id' => $order->id, 'attached_by_store_manager_id' => $this->mechanic->id])
        ->and($photo->attached_at)->not->toBeNull()
        ->and($photo->events->last()->only(['action', 'work_order_id', 'store_manager_id']))->toBe(['action' => WorkOrderPhotoEvent::ATTACHED, 'work_order_id' => $order->id, 'store_manager_id' => $this->mechanic->id])
        ->and($order->fresh()->revision)->toBe($order->revision)
        ->and(phLastText(PH_MECHANIC))->toContain('No se envían al cliente ni van en el informe');
});

it('«Dejar pendiente» no cambia nada y dice hasta cuándo', function () {
    phOpen();
    phSend(PH_MECHANIC, 'ABC123');
    $photo = WorkOrderPhoto::sole();

    phPress(PH_MECHANIC, "wop:k:{$photo->id}");

    expect($photo->fresh()->status)->toBe(WorkOrderPhoto::STATUS_PENDING)
        ->and(phLastText(PH_MECHANIC))->toContain('sigue pendiente hasta el');
});

it('un segundo gestor del mismo taller consulta las pendientes (atajo sin IA), ve la foto reenviada desde el almacenamiento privado y la asocia', function () {
    $order = phOpen();
    phSend(PH_MECHANIC, 'ABC123');
    $photo = WorkOrderPhoto::sole();
    $provider = new ScriptedAIProvider('openai');
    app()->instance(AIProviderInterface::class, $provider);

    phText(PH_MECHANIC_2, 'Fotos pendientes');

    expect($provider->calls)->toBe([])
        ->and(phOptions(PH_MECHANIC_2))->toBe(["wop:p:{$photo->id}"]);

    phPress(PH_MECHANIC_2, "wop:p:{$photo->id}");

    $image = phSent(PH_MECHANIC_2)->firstWhere('type', 'image');
    expect(phUploads())->toBe(1)
        ->and($image['image']['id'])->toStartWith('upload')
        ->and($image['image']['caption'])->toContain("Foto #{$photo->id}")->toContain('por Luis')
        ->and(phOptions(PH_MECHANIC_2))->toBe(["wop:a:{$photo->id}:{$order->id}:s", "wop:k:{$photo->id}"])
        ->and($photo->events()->where('action', WorkOrderPhotoEvent::RESENT)->sole()->store_manager_id)->toBe($this->mechanic2->id);

    phPress(PH_MECHANIC_2, "wop:a:{$photo->id}:{$order->id}:s");

    expect($photo->fresh()->only(['status', 'attached_by_store_manager_id']))->toBe(['status' => WorkOrderPhoto::STATUS_ATTACHED, 'attached_by_store_manager_id' => $this->mechanic2->id]);
});

it('si falla el reenvío lo dice y la foto sigue pendiente', function () {
    phOpen();
    phSend(PH_MECHANIC, 'ABC123');
    $photo = WorkOrderPhoto::sole();
    $this->uploadFails = true;

    phPress(PH_MECHANIC_2, "wop:p:{$photo->id}");

    expect(phLastText(PH_MECHANIC_2))->toContain("No pude enviarte la foto #{$photo->id}")
        ->and(phSent(PH_MECHANIC_2)->where('type', 'image'))->toHaveCount(0)
        ->and($photo->events()->where('action', WorkOrderPhotoEvent::RESENT)->count())->toBe(0);
});

it('la IA solo pide la lista de pendientes (show_pending_photos); el sistema la envía y la IA no asocia', function () {
    phOpen();
    phSend(PH_MECHANIC, 'ABC123');
    $provider = new ScriptedAIProvider('openai', ScriptedAIProvider::tool(WorkshopTools::SHOW_PENDING_PHOTOS), ScriptedAIProvider::text('Te envié la lista.'));
    app()->instance(AIProviderInterface::class, $provider);

    phText(PH_MECHANIC_2, '¿hay fotos sin asignar?');

    $tool = collect(end($provider->calls)['messages'])->where('role', 'tool')->map(fn ($m) => json_decode($m['content'], true))->first();
    expect($tool['data']['status'])->toBe('list_sent')
        ->and(phOptions(PH_MECHANIC_2))->toBe(['wop:p:' . WorkOrderPhoto::sole()->id])
        ->and(WorkOrderPhoto::sole()->status)->toBe(WorkOrderPhoto::STATUS_PENDING)
        ->and(collect($provider->calls[0]['tools'])->pluck('function.name'))->toContain(WorkshopTools::SHOW_ORDER_PHOTOS);
});

// ── Rechazos ─────────────────────────────────────────────────────────────

it('rechaza al gestor de otro taller, al gestor desactivado, otra placa y la orden finalizada; la foto sigue pendiente', function () {
    $order = phOpen();
    $other = phOpen('XYZ789');
    $foreignOrder = phOpen('ABC123', actor: WorkOrderActor::whatsapp($this->foreign));
    phSend(PH_MECHANIC, 'ABC123');
    $photo = WorkOrderPhoto::sole();

    // Otro taller (con un botón fabricado).
    phPress(PH_FOREIGN, "wop:a:{$photo->id}:{$order->id}:b");
    expect(phLastText(PH_FOREIGN))->toBe('Esa opción ya no está disponible para tu número.');

    // Orden de otro taller con la foto propia.
    phPress(PH_MECHANIC, "wop:a:{$photo->id}:{$foreignOrder->id}:b");
    expect(phTexts(PH_MECHANIC)->reverse()->values()[1])->toContain('no está disponible para este taller');

    // Otra placa.
    phPress(PH_MECHANIC, "wop:a:{$photo->id}:{$other->id}:b");
    expect(phTexts(PH_MECHANIC)->reverse()->values()[1])->toContain("La orden #{$other->id} es de XYZ789 y la foto #{$photo->id} es de ABC123");

    // Gestor desactivado.
    $this->mechanic2->update(['is_active' => false]);
    phPress(PH_MECHANIC_2, "wop:a:{$photo->id}:{$order->id}:b");
    expect(phLastText(PH_MECHANIC_2))->toBe('Esa opción ya no está disponible para tu número.');

    // Orden finalizada.
    finalizeOrder($order);
    phPress(PH_MECHANIC, "wop:a:{$photo->id}:{$order->id}:b");
    expect(phTexts(PH_MECHANIC)->reverse()->values()[1])->toContain("La orden #{$order->id} ya está finalizada y no admite fotos")
        // y vuelve a proponer con los datos vigentes: ya no hay órdenes abiertas de la placa.
        ->and(phTexts(PH_MECHANIC)->last())->toContain('No hay órdenes abiertas de ABC123');

    expect($photo->fresh()->only(['status', 'work_order_id']))->toBe(['status' => WorkOrderPhoto::STATUS_PENDING, 'work_order_id' => null])
        ->and($photo->events()->where('action', WorkOrderPhotoEvent::ATTACHED)->count())->toBe(0);
});

it('un gestor desactivado no puede registrar fotos: se le explica y no se guarda nada', function () {
    phOpen();
    $this->mechanic->update(['is_active' => false]);

    phSend(PH_MECHANIC, 'ABC123');

    expect(WorkOrderPhoto::count())->toBe(0)->and(PaymentReceipt::count())->toBe(0);
});

it('pulsar dos veces (o dos gestores en secuencia) no duplica la asociación', function () {
    $order = phOpen();
    phSend(PH_MECHANIC, 'ABC123');
    $photo = WorkOrderPhoto::sole();

    phPress(PH_MECHANIC, "wop:a:{$photo->id}:{$order->id}:b");
    phPress(PH_MECHANIC_2, "wop:a:{$photo->id}:{$order->id}:b");

    expect($photo->events()->where('action', WorkOrderPhotoEvent::ATTACHED)->count())->toBe(1)
        ->and($photo->fresh()->attached_by_store_manager_id)->toBe($this->mechanic->id)
        ->and(phLastText(PH_MECHANIC_2))->toContain("ya está asociada a la orden #{$order->id} (la asoció Luis)");
});

// ── Duplicados y fallos ──────────────────────────────────────────────────

it('el mismo mensaje (WAMID) dos veces no duplica la foto, la descarga ni la respuesta', function () {
    phOpen();

    phSend(PH_MECHANIC, 'ABC123', 'wamid.repetido');
    $sent = phSent(PH_MECHANIC)->count();
    phSend(PH_MECHANIC, 'ABC123', 'wamid.repetido');

    expect(WorkOrderPhoto::count())->toBe(1)
        ->and(phDownloads())->toBe(1)
        ->and(phSent(PH_MECHANIC)->count())->toBe($sent);
});

it('el webhook conserva el pie de foto y no procesa dos veces el mismo WAMID', function () {
    phOpen();
    config(['services.whatsapp.app_secret' => TEST_META_APP_SECRET]);
    $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'waba', 'changes' => [metaChange(messages: [[
        'from' => PH_MECHANIC, 'id' => 'wamid.webhook.1', 'timestamp' => (string) time(), 'type' => 'image',
        'image' => ['id' => 'midwebhook1', 'mime_type' => 'image/png', 'caption' => 'ABC123 llanta'],
    ]])]]]];
    $json = json_encode($payload);
    $headers = ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $json, TEST_META_APP_SECRET), 'Content-Type' => 'application/json'];

    $this->call('POST', '/api/whatsapp/webhook', [], [], [], $this->transformHeadersToServerVars($headers), $json)->assertOk();
    $this->call('POST', '/api/whatsapp/webhook', [], [], [], $this->transformHeadersToServerVars($headers), $json)->assertOk();

    expect(WorkOrderPhoto::sole()->only(['caption', 'plate', 'wamid']))->toBe(['caption' => 'ABC123 llanta', 'plate' => 'ABC123', 'wamid' => 'wamid.webhook.1']);
});

it('rechaza por el contenido real un archivo que no es imagen (aunque diga image/png) y borra lo descargado', function () {
    $this->media = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";

    phSend(PH_MECHANIC, 'ABC123');

    expect(WorkOrderPhoto::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(phLastText(PH_MECHANIC))->toContain('solo puedo guardar fotos JPG, PNG o WEBP');
});

it('rechaza un tipo declarado no permitido sin descargarlo', function () {
    phSend(PH_MECHANIC, 'ABC123', null, 'image', 'image/gif');

    expect(WorkOrderPhoto::count())->toBe(0)->and(phDownloads())->toBe(0)->and(phLastText(PH_MECHANIC))->toContain('JPG, PNG o WEBP');
});

it('rechaza un archivo demasiado grande y lo borra', function () {
    config(['services.workshop_photos.max_bytes' => 10]);

    phSend(PH_MECHANIC, 'ABC123');

    expect(WorkOrderPhoto::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(phLastText(PH_MECHANIC))->toContain('supera el tamaño máximo');
});

it('si falla la descarga lo dice y no guarda nada; un reintento posterior funciona', function () {
    phOpen();
    $this->downloadFails = true;

    phSend(PH_MECHANIC, 'ABC123', 'wamid.falla');

    expect(WorkOrderPhoto::count())->toBe(0)->and(phLastText(PH_MECHANIC))->toContain('No pude descargar la foto');

    $this->downloadFails = false;
    phSend(PH_MECHANIC, 'ABC123', 'wamid.falla');

    expect(WorkOrderPhoto::sole()->wamid)->toBe('wamid.falla');
});

it('si falla el almacenamiento en disco lo dice y no registra la foto', function () {
    $disk = Mockery::mock(Storage::disk('local'))->makePartial();
    $disk->shouldReceive('put')->andReturn(false);
    Storage::set('local', $disk);

    phSend(PH_MECHANIC, 'ABC123');

    expect(WorkOrderPhoto::count())->toBe(0)->and(phLastText(PH_MECHANIC))->toContain('No pude descargar la foto');
});

it('si falla el registro en la base de datos borra el archivo y lo dice', function () {
    WorkOrderPhoto::creating(fn () => throw new RuntimeException('base de datos caída'));

    phSend(PH_MECHANIC, 'ABC123');

    expect(WorkOrderPhoto::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and(phLastText(PH_MECHANIC))->toContain('No pude guardar la foto');
});

// ── Vencimiento y limpieza ───────────────────────────────────────────────

it('las fotos pendientes vencen y se borran sus archivos; las asociadas no; queda la trazabilidad', function () {
    $order = phOpen();
    phSend(PH_MECHANIC, 'ABC123');
    $attached = WorkOrderPhoto::sole();
    phPress(PH_MECHANIC, "wop:a:{$attached->id}:{$order->id}:b");
    $this->travel(10)->minutes();
    phSend(PH_MECHANIC, 'XYZ789');
    $pending = WorkOrderPhoto::latest('id')->first();
    $path = $pending->path;

    $this->travel(WorkOrderPhotoService::pendingDays() - 1)->days();
    expect(app(WorkOrderPhotoService::class)->pruneExpired())->toBe(0);

    $this->travel(2)->days();
    $this->artisan('workshop:prune-photos')->expectsOutput('Fotos pendientes vencidas: 1')->assertSuccessful();

    expect($pending->fresh()->only(['status', 'path']))->toBe(['status' => WorkOrderPhoto::STATUS_EXPIRED, 'path' => null])
        ->and($pending->fresh()->expired_at)->not->toBeNull()
        ->and(Storage::disk('local')->exists($path))->toBeFalse()
        ->and($pending->events()->pluck('action')->all())->toBe([WorkOrderPhotoEvent::RECEIVED, WorkOrderPhotoEvent::EXPIRED])
        ->and($attached->fresh()->status)->toBe(WorkOrderPhoto::STATUS_ATTACHED)
        ->and(Storage::disk('local')->exists($attached->path))->toBeTrue();

    phPress(PH_MECHANIC, "wop:k:{$pending->id}");
    expect(phLastText(PH_MECHANIC))->toContain('venció sin asociarse');
});

it('la limpieza se encola sola al recibir fotos, como mucho una vez por periodo', function () {
    Illuminate\Support\Facades\Queue::fake([App\Jobs\PruneWorkOrderPhotos::class]);
    phOpen();

    phSend(PH_MECHANIC, 'ABC123');
    phSend(PH_MECHANIC, 'ABC123');

    Illuminate\Support\Facades\Queue::assertPushed(App\Jobs\PruneWorkOrderPhotos::class, 1);
});

// ── Ver y retirar ────────────────────────────────────────────────────────

it('retira una foto mal asociada mientras la orden está abierta: vuelve a pendiente con trazabilidad', function () {
    $order = phOpen();
    phSend(PH_MECHANIC, 'ABC123');
    $photo = WorkOrderPhoto::sole();
    phPress(PH_MECHANIC, "wop:a:{$photo->id}:{$order->id}:b");

    phText(PH_MECHANIC_2, 'fotos orden ' . $order->id);
    expect(phSent(PH_MECHANIC_2)->where('type', 'image'))->toHaveCount(1)
        ->and(phOptions(PH_MECHANIC_2))->toBe(["wop:r:{$photo->id}:{$order->id}"]);

    phPress(PH_MECHANIC_2, "wop:r:{$photo->id}:{$order->id}");

    expect($photo->fresh()->only(['status', 'work_order_id', 'attached_by_store_manager_id']))->toBe(['status' => WorkOrderPhoto::STATUS_PENDING, 'work_order_id' => null, 'attached_by_store_manager_id' => null])
        ->and($photo->events()->pluck('action')->all())->toBe([WorkOrderPhotoEvent::RECEIVED, WorkOrderPhotoEvent::ATTACHED, WorkOrderPhotoEvent::RESENT, WorkOrderPhotoEvent::DETACHED])
        ->and($photo->events()->where('action', WorkOrderPhotoEvent::DETACHED)->sole()->store_manager_id)->toBe($this->mechanic2->id)
        ->and(phTexts(PH_MECHANIC_2)->reverse()->values()[1])->toContain("Foto #{$photo->id} retirada de la Orden #{$order->id}");
});

it('no permite retirar fotos de una orden finalizada', function () {
    $order = phOpen();
    phSend(PH_MECHANIC, 'ABC123');
    $photo = WorkOrderPhoto::sole();
    phPress(PH_MECHANIC, "wop:a:{$photo->id}:{$order->id}:b");
    finalizeOrder($order);

    phPress(PH_MECHANIC, "wop:r:{$photo->id}:{$order->id}");

    expect($photo->fresh()->only(['status', 'work_order_id']))->toBe(['status' => WorkOrderPhoto::STATUS_ATTACHED, 'work_order_id' => $order->id])
        ->and(phLastText(PH_MECHANIC))->toContain('está finalizada: sus fotos ya no se pueden retirar');

    // Verlas sí, sin opción de retirar.
    phText(PH_MECHANIC, "fotos de la orden #{$order->id}");
    expect(phLastText(PH_MECHANIC))->toContain('La orden está finalizada')->and(phSent(PH_MECHANIC)->where('type', 'image'))->toHaveCount(1);
});

// ── Dominio: opcionales y fuera del informe ─────────────────────────────

it('las fotos no impiden finalizar (el resumen previo sigue vigente) y el informe al propietario no incluye fotos', function () {
    $order = phOpen('ABC123', ['customer_phone' => PH_CUSTOMER], evidence: ReportAuthorizationEvidence::panelAction('t'));
    app(WorkOrderLifecycleHandler::class)->sendConfirmation($order, PH_MECHANIC);
    $finalize = phOptions(PH_MECHANIC)[0];

    phSend(PH_MECHANIC, 'ABC123');
    $photo = WorkOrderPhoto::sole();
    phPress(PH_MECHANIC, "wop:a:{$photo->id}:{$order->id}:b");

    phPress(PH_MECHANIC, $finalize);
    expect($order->fresh()->status)->toBe(WorkOrder::STATUS_FINALIZED);

    $uploadsBefore = phUploads();
    $result = app(WorkOrderReportService::class)->request($order->fresh(), $this->actor, WorkOrderReportService::MODE_SEND, 'k:fotos');

    $toCustomer = Http::recorded(fn (HttpRequest $r) => str_contains($r->body(), PH_CUSTOMER));
    expect($result->ok())->toBeTrue()
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT)
        ->and($toCustomer)->not->toBeEmpty()
        ->and($toCustomer->filter(fn ($p) => str_contains($p[0]->body(), '"image"') || str_contains($p[0]->body(), 'work_order_photos')))->toBeEmpty()
        ->and(phUploads())->toBe($uploadsBefore)
        ->and($photo->fresh()->status)->toBe(WorkOrderPhoto::STATUS_ATTACHED);
});
