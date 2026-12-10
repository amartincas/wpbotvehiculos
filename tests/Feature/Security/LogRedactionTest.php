<?php

/*
 * Los logs no deben contener datos del cliente: texto de mensajes,
 * transcripciones, teléfonos, placas, costos, ubicaciones ni payloads de
 * Meta. Se capturan TODOS los registros reales (Log::listen) y se buscan los
 * datos sensibles usados en cada escenario.
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Store;
use App\Services\Conversations\ConversationContext;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\AI\Providers\AIProviderException;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\AI\Providers\AIResponse;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedAIProvider;

const LR_PHONE = '573001112233';
const LR_SENSITIVE = [LR_PHONE, 'ABC123', '85000', '85.000', 'cambio de aceite', 'ochenta y cinco mil', '4.6097', '-74.0817', 'Calle 80'];

beforeEach(function () {
    config(['services.whatsapp.app_secret' => TEST_META_APP_SECRET]);

    $this->logs = [];
    Log::listen(function (MessageLogged $event) {
        $this->logs[] = $event->message . ' ' . json_encode($event->context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    });

    $this->store = Store::factory()->create();
});

function logsMentioning(array $logs, string $needle): array
{
    return array_values(array_filter($logs, fn (string $line) => str_contains(mb_strtolower($line), mb_strtolower($needle))));
}

function expectNoSensitiveData(array $logs): void
{
    foreach (LR_SENSITIVE as $needle) {
        expect(logsMentioning($logs, $needle))->toBe([], "Los logs contienen «{$needle}»");
    }
}

/** Contacto sin registro: contexto único (guest), sin selección. */
function runMessageJob(?string $body, string $type = 'text', ?string $mediaId = null): void
{
    app()->call([new ProcessWhatsAppMessage(LR_PHONE, $body, 'wamid.lr.' . uniqid(), $type, $mediaId), 'handle']);
}

it('el webhook no registra el texto, el remitente, el referral ni el payload crudo', function () {
    Queue::fake();

    $message = metaTextMessage(LR_PHONE, 'Placa ABC123, cambio de aceite por 85000', 'wamid.lr.in');
    $message['referral'] = ['source_id' => 'ad-1', 'body' => 'cambio de aceite'];

    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [$message])))->assertOk();

    expect(logsMentioning($this->logs, 'INCOMING_MESSAGE'))->toHaveCount(1)
        ->and(logsMentioning($this->logs, 'wamid.lr.in'))->not->toBe([]);
    expectNoSensitiveData($this->logs);
    expect(logsMentioning($this->logs, '"messages"'))->toBe([]);
});

it('el webhook no registra coordenadas ni dirección de una ubicación', function () {
    Queue::fake();

    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [[
        'from' => LR_PHONE,
        'id' => 'wamid.lr.loc',
        'timestamp' => (string) now()->timestamp,
        'type' => 'location',
        'location' => ['latitude' => 4.6097, 'longitude' => -74.0817, 'address' => 'Calle 80 # 10-20', 'name' => 'Taller'],
    ]])))->assertOk();

    expect(logsMentioning($this->logs, 'LOCATION_RECEIVED'))->toHaveCount(1);
    expectNoSensitiveData($this->logs);
});

it('el job no registra el mensaje, la respuesta de la IA ni el teléfono', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);
    app()->instance(AIProviderInterface::class, new ScriptedAIProvider('openai',
        ScriptedAIProvider::text('Registré el cambio de aceite de ABC123 por $85.000'),
    ));

    runMessageJob('Placa ABC123, cambio de aceite, 85000');

    expect(logsMentioning($this->logs, 'AI_AGENT_REPLY'))->toHaveCount(1);
    expectNoSensitiveData($this->logs);
});

it('el job no registra la transcripción de un audio', function () {
    config(['ai.agent.primary.api_key' => 'sk-test', 'services.whatsapp.graph_version' => 'v20.0']);
    Http::fake([
        'graph.facebook.com/v20.0/media-lr' => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=media-lr']),
        'lookaside.fbsbx.com/*' => Http::response('OggS-audio', 200, ['Content-Type' => 'audio/ogg']),
        'api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'cambio de aceite placa ABC123 ochenta y cinco mil']),
        'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]]),
    ]);
    app()->instance(AIProviderInterface::class, new ScriptedAIProvider('openai', ScriptedAIProvider::text('Listo')));

    runMessageJob(null, 'audio', 'media-lr');

    // La transcripción sí llegó a la conversación (no es que el audio se haya ignorado)...
    expect(WhatsAppMessage::where('role', 'user')->value('content'))->toContain('ochenta y cinco mil')
        ->and(logsMentioning($this->logs, 'WhatsApp media downloaded successfully'))->toHaveCount(1);
    // ...pero no a los logs.
    expectNoSensitiveData($this->logs);
});

it('el job no registra el detalle de un fallo del proveedor de IA', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);
    app()->instance(AIProviderInterface::class, new ScriptedAIProvider('openai',
        new AIProviderException(AIProviderException::HTTP_ERROR, 'HTTP 400: eco de la petición: cambio de aceite ABC123 ' . LR_PHONE, 'openai'),
    ));

    runMessageJob('Placa ABC123, cambio de aceite');

    expect(logsMentioning($this->logs, 'AI_AGENT_UNAVAILABLE'))->toHaveCount(1);
    expectNoSensitiveData($this->logs);
});

it('el job registra la clase de una excepción inesperada, no su mensaje', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);
    app()->instance(AIProviderInterface::class, new class implements AIProviderInterface {
        public function chat(array $messages, array $tools = []): AIResponse
        {
            throw new RuntimeException("SQLSTATE[23000]: values ('" . LR_PHONE . "', 'placa ABC123 cambio de aceite 85000')");
        }

        public function name(): string
        {
            return 'roto';
        }
    });

    runMessageJob('Placa ABC123');

    expect(logsMentioning($this->logs, 'RuntimeException'))->toHaveCount(1);
    expectNoSensitiveData($this->logs);
});

it('un fallo de entrega registra solo código y título de Meta, sin el destinatario', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.alert']]])]);
    User::factory()->create(['is_super_admin' => true, 'whatsapp' => '573009998877']);
    WhatsAppMessage::create([
        ...ConversationContext::workshop($this->store)->attributes(), 'customer_phone' => LR_PHONE, 'role' => 'assistant',
        'content' => 'Tu mantenimiento de ABC123 costó 85000', 'wamid' => 'wamid.lr.failed',
    ]);

    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [], [[
        'id' => 'wamid.lr.failed',
        'status' => 'failed',
        'timestamp' => (string) now()->timestamp,
        'recipient_id' => LR_PHONE,
        'errors' => [['code' => 131026, 'title' => 'Message undeliverable', 'message' => 'Recipient ' . LR_PHONE . ' cannot be reached', 'error_data' => ['details' => 'Número ' . LR_PHONE]]],
    ]])))->assertOk();

    expect(logsMentioning($this->logs, '131026'))->not->toBe([])
        ->and(logsMentioning($this->logs, 'DELIVERY_ALERT'))->toHaveCount(1);
    expectNoSensitiveData($this->logs);
    expect(logsMentioning($this->logs, '573009998877'))->toBe([]);
});
