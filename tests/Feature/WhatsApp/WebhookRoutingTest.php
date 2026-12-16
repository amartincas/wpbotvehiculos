<?php

/*
 * Webhook del número CENTRAL: resuelve la plataforma, no un taller. El
 * contexto (taller / propietario / sin registro) lo resuelve el job.
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Conversation;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSession;
use App\Services\Conversations\ConversationContext;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config([
        'services.whatsapp.app_secret' => TEST_META_APP_SECRET,
        'services.whatsapp.graph_version' => 'v20.0',
    ]);
    Queue::fake();
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);

    $this->storeA = Store::factory()->subscribed()->create(['name' => 'Taller A']);
    $this->storeB = Store::factory()->subscribed()->create(['name' => 'Taller B']);
});

function pushedJobsFrom(string $phone): \Illuminate\Support\Collection
{
    return Queue::pushed(ProcessWhatsAppMessage::class, fn ($job) => $job->from === $phone);
}

it('recibe un mensaje en el número central y lo encola por teléfono, sin taller ni conversación', function () {
    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [metaTextMessage('573001112233', 'hola', 'wamid.central.1')])))
        ->assertOk()
        ->assertSee('EVENT_RECEIVED');

    $job = pushedJobsFrom('573001112233')->first();

    expect($job)->not->toBeNull()
        ->and($job->messageBody)->toBe('hola')
        ->and($job->phoneId)->toBe('wamid.central.1')
        ->and($job->messageType)->toBe('text')
        // La conversación la crea el job al resolver el contexto, no el webhook.
        ->and(Conversation::count())->toBe(0)
        ->and(WhatsAppSession::where('phone', '573001112233')->value('last_inbound_at'))->not->toBeNull();
});

it('responde 200 e ignora un phone_number_id distinto del central', function () {
    postMetaWebhook(metaPayload(metaChange('phone_number_id_DESCONOCIDO', [metaTextMessage('573001112233', 'hola')])))
        ->assertOk();

    Queue::assertNothingPushed();
    Http::assertNothingSent();
    expect(Conversation::count())->toBe(0)
        ->and(WhatsAppMessage::count())->toBe(0)
        ->and(WhatsAppSession::count())->toBe(0);
});

it('sin número central configurado ignora todo', function () {
    config(['services.whatsapp.phone_number_id' => null]);

    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [metaTextMessage('573001112233', 'hola')])))
        ->assertOk();

    Queue::assertNothingPushed();
});

it('procesa todos los entries y changes del central e ignora los ajenos en el mismo POST', function () {
    postMetaWebhook(metaPayload(
        metaChange(TEST_CENTRAL_PNID, [metaTextMessage('573001112233', 'hola A')]),
        metaChange(TEST_CENTRAL_PNID, [metaTextMessage('573004445566', 'hola B')]),
        metaChange('phone_number_id_DESCONOCIDO', [metaTextMessage('573007778899', 'nadie')]),
    ))->assertOk();

    expect(pushedJobsFrom('573001112233'))->toHaveCount(1)
        ->and(pushedJobsFrom('573004445566'))->toHaveCount(1);
    Queue::assertPushed(ProcessWhatsAppMessage::class, 2);
});

it('procesa todos los mensajes de un mismo change', function () {
    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [
        metaTextMessage('573001112233', 'uno'),
        metaTextMessage('573004445566', 'dos'),
    ])))->assertOk();

    Queue::assertPushed(ProcessWhatsAppMessage::class, 2);
});

it('es idempotente por WAMID: un reintento de Meta no duplica el job', function () {
    $payload = metaPayload(metaChange(TEST_CENTRAL_PNID, [metaTextMessage('573001112233', 'hola', 'wamid.REPETIDO')]));

    postMetaWebhook($payload)->assertOk();
    postMetaWebhook($payload)->assertOk();

    Queue::assertPushed(ProcessWhatsAppMessage::class, 1);
});

it('actualiza estados de entrega del número central e ignora los de otro número', function () {
    $message = WhatsAppMessage::create([
        ...ConversationContext::workshop($this->storeA)->attributes(),
        'customer_phone' => '573001112233',
        'role' => 'assistant',
        'content' => 'respuesta',
        'wamid' => 'wamid.CENTRAL',
    ]);

    postMetaWebhook(metaPayload(metaChange('phone_number_id_OTRO', [], [
        ['id' => 'wamid.CENTRAL', 'status' => 'read', 'recipient_id' => '573001112233'],
    ])))->assertOk();
    expect($message->fresh()->delivery_status)->toBeNull();

    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [], [
        ['id' => 'wamid.CENTRAL', 'status' => 'delivered', 'recipient_id' => '573001112233'],
    ])))->assertOk();
    expect($message->fresh()->delivery_status)->toBe('delivered');
});

it('encola respuestas interactivas (botón y lista) con el id de la opción', function (string $kind) {
    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [
        metaInteractiveReply('573001112233', 'ctx:owner', 'Mis vehículos', $kind),
    ])))->assertOk();

    $job = pushedJobsFrom('573001112233')->first();

    expect($job->messageType)->toBe('interactive')
        ->and($job->replyId)->toBe('ctx:owner')
        ->and($job->messageBody)->toBe('Mis vehículos');
})->with(['button_reply', 'list_reply']);

it('encola el botón de respuesta rápida de una plantilla con su payload', function () {
    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [[
        'from' => '573001112233',
        'id' => 'wamid.tpl.btn',
        'timestamp' => (string) now()->timestamp,
        'type' => 'button',
        'button' => ['text' => 'Sí, acepto', 'payload' => 'consent:yes'],
    ]])))->assertOk();

    $job = pushedJobsFrom('573001112233')->first();

    expect($job->messageType)->toBe('button')
        ->and($job->replyId)->toBe('consent:yes')
        ->and($job->messageBody)->toBe('Sí, acepto');
});

it('no encola tipos sin flujo propio (ubicación) ni responde', function (array $message) {
    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [[
        'from' => '573001112233',
        'id' => 'wamid.tipo.' . $message['type'],
        'timestamp' => (string) now()->timestamp,
        ...$message,
    ]])))->assertOk();

    Queue::assertNothingPushed();
    Http::assertNothingSent();
    expect(WhatsAppMessage::count())->toBe(0);
})->with([
    'ubicación' => [['type' => 'location', 'location' => ['latitude' => 4.6, 'longitude' => -74.08]]],
]);

it('imagen y documento se encolan con su media, MIME y pie de foto (el job decide si es comprobante o foto de una orden)', function (array $message, string $mime, ?string $caption) {
    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [[
        'from' => '573001112233',
        'id' => 'wamid.tipo.' . $message['type'],
        'timestamp' => (string) now()->timestamp,
        ...$message,
    ]])))->assertOk();

    $job = pushedJobsFrom('573001112233')->sole();

    expect($job->messageType)->toBe($message['type'])
        ->and($job->mediaId)->toBe($message[$message['type']]['id'])
        ->and($job->mimeType)->toBe($mime)
        ->and($job->messageBody)->toBe($caption);
    Http::assertNothingSent();
})->with([
    'imagen' => [['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg', 'caption' => 'comprobante']], 'image/jpeg', 'comprobante'],
    'documento' => [['type' => 'document', 'document' => ['id' => 'media-2', 'mime_type' => 'application/pdf']], 'application/pdf', null],
]);

it('cualquier mensaje entrante abre la ventana de 24 h del teléfono (también de un encargado)', function () {
    $manager = $this->storeA->managers()->create(['name' => 'Encargado', 'phone' => '573009990000']);
    expect($manager->canReceiveFreeText())->toBeFalse();

    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [metaTextMessage('573009990000', 'hola')])))
        ->assertOk();

    expect($manager->fresh()->canReceiveFreeText())->toBeTrue()
        ->and(pushedJobsFrom('573009990000'))->toHaveCount(1);
});

describe('comando STORE del superadmin', function () {
    it('el superadmin cambia el estado de un taller y recibe la confirmación por el número central', function () {
        User::factory()->create(['is_super_admin' => true, 'whatsapp' => '573008887766']);

        postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [metaTextMessage('573008887766', "STORE {$this->storeB->id} INACTIVE")])))
            ->assertOk();

        expect($this->storeB->fresh()->status)->toBe('inactive');
        Queue::assertNothingPushed();
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/' . TEST_CENTRAL_PNID . '/messages')
            && $request['to'] === '573008887766');
    });

    it('un contacto que no es superadmin no puede usar el comando: su mensaje va al flujo general', function () {
        postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [metaTextMessage('573001112233', "STORE {$this->storeB->id} INACTIVE")])))
            ->assertOk();

        expect($this->storeB->fresh()->status)->toBe('active')
            ->and(pushedJobsFrom('573001112233'))->toHaveCount(1);
    });
});
