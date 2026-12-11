<?php

/*
 * Fallback automático de credenciales.
 *
 * IA:       panel → AI_PRIMARY_* → AI_FALLBACK_* (solo OpenAI), una llamada
 *           por fuente, sin pasar de fuente ante solicitudes inválidas.
 * WhatsApp: panel → WHATSAPP_* solo ante rechazo definitivo de credencial y
 *           con el MISMO phone_number_id; nunca ante timeout, red, 429 o 5xx.
 * En ambos casos cada operación nueva empieza otra vez por el panel.
 */

use App\Models\WhatsAppPlatformSetting;
use App\Services\AI\Providers\AIProviderException;
use App\Services\AI\Providers\AIProviderFactory;
use App\Services\WhatsAppService;
use App\Services\WhatsAppStatusTracker;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

const CF_PNID = '109876543210';
const CF_PANEL_TOKEN = 'EAAG-cf-panel-token-1111';
const CF_ENV_TOKEN = 'EAAG-cf-env-token-2222';
const CF_PANEL_KEY = 'sk-cf-panel-key-aaaa';
const CF_PRIMARY_KEY = 'sk-cf-env-primary-bbbb';
const CF_FALLBACK_KEY = 'sk-cf-env-fallback-cccc';
const CF_SECRETS = [CF_PANEL_TOKEN, CF_ENV_TOKEN, CF_PANEL_KEY, CF_PRIMARY_KEY, CF_FALLBACK_KEY];

function cfOk(string $content = 'ok'): \GuzzleHttp\Promise\PromiseInterface
{
    return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => $content]]]]);
}

function cfAuthHeader(HttpRequest $request): string
{
    return (string) ($request->header('Authorization')[0] ?? '');
}

/**
 * Http::fake por credencial: $behaviors[secreto] = respuesta o closure (que
 * puede lanzar ConnectionException). Registra el orden de las credenciales.
 */
function cfFake(array &$behaviors, array &$calls): void
{
    Http::fake(function (HttpRequest $request) use (&$behaviors, &$calls) {
        $auth = cfAuthHeader($request);

        foreach ($behaviors as $secret => $behavior) {
            if ($auth === "Bearer {$secret}") {
                $calls[] = $secret;

                return $behavior instanceof Closure ? $behavior($request) : $behavior;
            }
        }

        $calls[] = 'other:' . $request->url();

        return Http::response('unexpected', 599);
    });
}

beforeEach(function () {
    WhatsAppPlatformSetting::flushCache();

    $this->logs = [];
    Log::listen(function (MessageLogged $event) {
        $this->logs[] = $event->message . ' ' . json_encode($event->context);
    });

    $this->calls = [];
    $this->behaviors = [];
    cfFake($this->behaviors, $this->calls);
});

afterEach(function () {
    foreach ($this->logs as $line) {
        foreach (CF_SECRETS as $secret) {
            expect($line)->not->toContain($secret);
        }
    }
});

function cfLogged(array $logs, string $needle): array
{
    return array_values(array_filter($logs, fn (string $line) => str_contains($line, $needle)));
}

// ── IA ──────────────────────────────────────────────────────────────────

describe('IA: fallback automático', function () {
    beforeEach(function () {
        config([
            'ai.agent.primary' => ['name' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'api_key' => CF_PRIMARY_KEY, 'model' => 'gpt-4o-mini', 'timeout' => 5],
            'ai.agent.fallback' => ['name' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'api_key' => CF_FALLBACK_KEY, 'model' => 'gpt-4.1-mini', 'timeout' => 5],
        ]);
        WhatsAppPlatformSetting::current()->update(['ai_provider' => 'openai', 'ai_model' => 'gpt-4o', 'ai_api_key' => CF_PANEL_KEY]);
    });

    it('si falla el panel responde AI_PRIMARY_* y se registra fuente y causa', function (Closure $failure, string $cause) {
        $this->behaviors = [CF_PANEL_KEY => $failure, CF_PRIMARY_KEY => cfOk('desde env primario')];

        $response = AIProviderFactory::make()->chat([['role' => 'user', 'content' => 'hola']]);

        expect($response->content)->toBe('desde env primario')
            ->and($this->calls)->toBe([CF_PANEL_KEY, CF_PRIMARY_KEY]);

        $fallbackLog = cfLogged($this->logs, 'AI_FALLBACK');
        expect($fallbackLog)->toHaveCount(1)
            ->and($fallbackLog[0])->toContain('"source":"env_primary"')
            ->and($fallbackLog[0])->toContain('"source":"panel"')
            ->and($fallbackLog[0])->toContain("\"cause\":\"{$cause}\"");
    })->with([
        'credencial rechazada (401)' => [fn () => fn () => Http::response(['error' => ['message' => 'bad key']], 401), 'auth'],
        'modelo inexistente (404)' => [fn () => fn () => Http::response(['error' => ['message' => 'no model']], 404), 'not_found'],
        'límite (429)' => [fn () => fn () => Http::response('slow down', 429), 'rate_limited'],
        'caída (500)' => [fn () => fn () => Http::response('boom', 500), 'server_error'],
        'caída (503)' => [fn () => fn () => Http::response('down', 503), 'server_error'],
        'timeout' => [fn () => fn () => throw new ConnectionException('cURL error 28: Operation timed out'), 'timeout'],
        'error de red' => [fn () => fn () => throw new ConnectionException('Could not resolve host'), 'connection'],
        'respuesta inválida' => [fn () => fn () => Http::response(['foo' => 'bar']), 'invalid_response'],
    ]);

    it('si fallan panel y AI_PRIMARY_* responde AI_FALLBACK_*', function () {
        $this->behaviors = [
            CF_PANEL_KEY => Http::response('down', 503),
            CF_PRIMARY_KEY => Http::response(['error' => ['message' => 'bad key']], 401),
            CF_FALLBACK_KEY => cfOk('desde env respaldo'),
        ];

        $response = AIProviderFactory::make()->chat([['role' => 'user', 'content' => 'hola']]);

        expect($response->content)->toBe('desde env respaldo')
            ->and($this->calls)->toBe([CF_PANEL_KEY, CF_PRIMARY_KEY, CF_FALLBACK_KEY])
            ->and(cfLogged($this->logs, 'AI_FALLBACK')[0])->toContain('"source":"env_fallback"');
        Http::assertSent(fn (HttpRequest $r) => cfAuthHeader($r) === 'Bearer ' . CF_FALLBACK_KEY && $r['model'] === 'gpt-4.1-mini');
    });

    it('si todas las fuentes fallan devuelve el error controlado, con una sola llamada por fuente', function () {
        $this->behaviors = [
            CF_PANEL_KEY => Http::response('down', 503),
            CF_PRIMARY_KEY => fn () => throw new ConnectionException('timed out'),
            CF_FALLBACK_KEY => Http::response('slow down', 429),
        ];

        try {
            AIProviderFactory::make()->chat([['role' => 'user', 'content' => 'hola']]);
            $this->fail('debió lanzar');
        } catch (AIProviderException $e) {
            expect($e->reason)->toBe(AIProviderException::ALL_FAILED);
        }

        expect($this->calls)->toBe([CF_PANEL_KEY, CF_PRIMARY_KEY, CF_FALLBACK_KEY])
            ->and(cfLogged($this->logs, 'AI_ALL_PROVIDERS_FAILED'))->toHaveCount(1);
    });

    it('en el siguiente mensaje (nuevo job) vuelve a intentar primero con el panel', function () {
        $this->behaviors = [CF_PANEL_KEY => Http::response('down', 503), CF_PRIMARY_KEY => cfOk('env')];
        $ai = AIProviderFactory::make();

        expect($ai->chat([['role' => 'user', 'content' => 'uno']])->content)->toBe('env');

        // El panel se recupera: el siguiente job (instancia nueva) lo usa.
        $this->behaviors[CF_PANEL_KEY] = cfOk('panel');
        $this->calls = [];

        expect(AIProviderFactory::make()->chat([['role' => 'user', 'content' => 'dos']])->content)->toBe('panel')
            ->and($this->calls)->toBe([CF_PANEL_KEY]);
    });

    it('dentro del mismo mensaje no reintenta una fuente que ya falló (acota el tiempo del job)', function () {
        $this->behaviors = [CF_PANEL_KEY => fn () => throw new \Illuminate\Http\Client\ConnectionException('Operation timed out'), CF_PRIMARY_KEY => cfOk('env')];
        $ai = AIProviderFactory::make();

        // Rondas sucesivas de tools de un mismo mensaje: el panel colgado cuesta un solo timeout.
        foreach (['r1', 'r2', 'r3'] as $round) {
            expect($ai->chat([['role' => 'user', 'content' => $round]])->content)->toBe('env');
        }

        expect($this->calls)->toBe([CF_PANEL_KEY, CF_PRIMARY_KEY, CF_PRIMARY_KEY, CF_PRIMARY_KEY]);
    });

    it('un cambio de fuente a mitad del ciclo de tools conserva tool_calls, ids y respuestas', function () {
        $this->behaviors = [
            CF_PANEL_KEY => Http::response(['choices' => [['message' => ['content' => null, 'tool_calls' => [
                ['id' => 'call_abc', 'type' => 'function', 'function' => ['name' => 'buscar', 'arguments' => '{"placa":"X1"}']],
            ]]]]]),
            CF_PRIMARY_KEY => cfOk('respuesta final'),
        ];
        $ai = AIProviderFactory::make();

        $messages = [['role' => 'user', 'content' => 'historial de X1']];
        $first = $ai->chat($messages, [['type' => 'function', 'function' => ['name' => 'buscar', 'parameters' => ['type' => 'object']]]]);
        expect($first->toolCalls)->toBe([['id' => 'call_abc', 'name' => 'buscar', 'arguments' => '{"placa":"X1"}']]);

        // Segunda ronda: el panel cae; el .env recibe la conversación completa.
        $this->behaviors[CF_PANEL_KEY] = Http::response('down', 503);
        $sent = null;
        $this->behaviors[CF_PRIMARY_KEY] = function (HttpRequest $request) use (&$sent) {
            $sent = $request->data();

            return cfOk('respuesta final');
        };
        $messages[] = $first->toAssistantMessage();
        $messages[] = ['role' => 'tool', 'tool_call_id' => 'call_abc', 'content' => '{"ok":true}'];

        expect($ai->chat($messages)->content)->toBe('respuesta final')
            ->and($sent['messages'])->toBe($messages)
            ->and($sent['messages'][1]['tool_calls'][0]['id'])->toBe('call_abc')
            ->and($sent['messages'][2]['tool_call_id'])->toBe('call_abc')
            ->and($this->calls)->toBe([CF_PANEL_KEY, CF_PANEL_KEY, CF_PRIMARY_KEY]);
    });

    it('si todas las fuentes ya fallaron en el mensaje, no vuelve a llamar a ninguna', function () {
        $this->behaviors = [CF_PANEL_KEY => Http::response('down', 503), CF_PRIMARY_KEY => Http::response('down', 503), CF_FALLBACK_KEY => Http::response('down', 503)];
        $ai = AIProviderFactory::make();

        expect(fn () => $ai->chat([['role' => 'user', 'content' => 'uno']]))->toThrow(AIProviderException::class);
        $this->calls = [];
        expect(fn () => $ai->chat([['role' => 'user', 'content' => 'dos']]))->toThrow(AIProviderException::class)
            ->and($this->calls)->toBe([]);
    });

    it('una solicitud inválida (400/413/422) no pasa a otra fuente', function (int $status) {
        $this->behaviors = [CF_PANEL_KEY => Http::response(['error' => ['message' => 'context_length_exceeded']], $status), CF_PRIMARY_KEY => cfOk()];

        try {
            AIProviderFactory::make()->chat([['role' => 'user', 'content' => 'hola']]);
            $this->fail('debió lanzar');
        } catch (AIProviderException $e) {
            expect($e->cause())->toBe(AIProviderException::CAUSE_INVALID_REQUEST)
                ->and($e->allowsFallback())->toBeFalse();
        }

        expect($this->calls)->toBe([CF_PANEL_KEY])
            ->and(cfLogged($this->logs, 'AI_REQUEST_REJECTED'))->toHaveCount(1);
    })->with([400, 413, 422]);

    it('dos fuentes idénticas se llaman una sola vez', function () {
        config(['ai.agent.primary.api_key' => CF_PANEL_KEY, 'ai.agent.primary.model' => 'gpt-4o']);
        $this->behaviors = [CF_PANEL_KEY => Http::response('down', 503), CF_FALLBACK_KEY => cfOk('respaldo')];

        $ai = AIProviderFactory::make();

        expect($ai->name())->toBe('openai>openai')
            ->and($ai->chat([['role' => 'user', 'content' => 'hola']])->content)->toBe('respaldo')
            ->and($this->calls)->toBe([CF_PANEL_KEY, CF_FALLBACK_KEY]);
    });

    it('los proveedores no habilitados nunca se ejecutan', function () {
        // Panel con Grok guardado, AI_PRIMARY_* xAI y AI_FALLBACK_* Gemini.
        WhatsAppPlatformSetting::current()->update(['ai_provider' => 'grok', 'ai_model' => 'grok-3', 'ai_api_key' => CF_PANEL_KEY]);
        config([
            'ai.agent.primary' => ['name' => 'xai', 'base_url' => 'https://api.x.ai/v1', 'api_key' => CF_PRIMARY_KEY, 'model' => 'grok-3', 'timeout' => 5],
            'ai.agent.fallback' => ['name' => 'gemini', 'base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai', 'api_key' => CF_FALLBACK_KEY, 'model' => 'gemini-2.5-flash', 'timeout' => 5],
        ]);
        $this->behaviors = [CF_PANEL_KEY => cfOk(), CF_PRIMARY_KEY => cfOk(), CF_FALLBACK_KEY => cfOk()];

        $ai = AIProviderFactory::make();

        expect($ai->name())->toBe('')
            ->and(fn () => $ai->chat([['role' => 'user', 'content' => 'hola']]))
            ->toThrow(fn (AIProviderException $e) => expect($e->reason)->toBe(AIProviderException::NOT_CONFIGURED))
            ->and($this->calls)->toBe([])
            ->and(cfLogged($this->logs, 'AI_PROVIDER_NOT_ENABLED'))->toHaveCount(2);
    });

    it('con el panel en OpenAI y el .env no habilitado, un fallo del panel no prueba otros proveedores', function () {
        config([
            'ai.agent.primary' => ['name' => 'xai', 'base_url' => 'https://api.x.ai/v1', 'api_key' => CF_PRIMARY_KEY, 'model' => 'grok-3', 'timeout' => 5],
            'ai.agent.fallback' => ['name' => 'openai', 'base_url' => 'https://api.x.ai/v1', 'api_key' => CF_FALLBACK_KEY, 'model' => 'grok-3', 'timeout' => 5],
        ]);
        $this->behaviors = [CF_PANEL_KEY => Http::response('down', 503), CF_PRIMARY_KEY => cfOk(), CF_FALLBACK_KEY => cfOk()];

        expect(fn () => AIProviderFactory::make()->chat([['role' => 'user', 'content' => 'hola']]))
            ->toThrow(fn (AIProviderException $e) => expect($e->reason)->toBe(AIProviderException::ALL_FAILED));

        expect($this->calls)->toBe([CF_PANEL_KEY]);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.x.ai'));
    });
});

// ── WhatsApp ────────────────────────────────────────────────────────────

describe('WhatsApp: fallback restringido', function () {
    beforeEach(function () {
        config([
            'services.whatsapp.graph_version' => 'v20.0',
            'services.whatsapp.phone_number_id' => CF_PNID,
            'services.whatsapp.access_token' => CF_ENV_TOKEN,
            'services.whatsapp.display_phone' => '573105556677',
        ]);
        WhatsAppPlatformSetting::current()->update([
            'wa_phone_number_id' => CF_PNID,
            'wa_access_token' => CF_PANEL_TOKEN,
            'wa_display_phone' => '573105556677',
        ]);
        $this->sendUrl = 'https://graph.facebook.com/v20.0/' . CF_PNID . '/messages';
        $this->messageId = 4242;
    });

    function cfMetaOk(string $wamid = 'wamid.ok'): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['messages' => [['id' => $wamid]]]);
    }

    it('credencial del panel rechazada: reintenta UNA vez con el .env, mismo número', function (int $status, int $code) {
        $this->behaviors = [
            CF_PANEL_TOKEN => Http::response(['error' => ['message' => 'Invalid OAuth access token', 'code' => $code]], $status),
            CF_ENV_TOKEN => cfMetaOk('wamid.env'),
        ];

        expect(WhatsAppService::sendMessage('573001112233', 'hola', $this->messageId))->toBeTrue()
            ->and($this->calls)->toBe([CF_PANEL_TOKEN, CF_ENV_TOKEN])
            // Un único registro de entrega, con el WAMID del envío que sí salió.
            ->and(WhatsAppStatusTracker::getWamidForMessage($this->messageId))->toBe('wamid.env')
            ->and(WhatsAppStatusTracker::getStatusForMessage($this->messageId))->toBe('pending');

        // Mismo remitente (phone_number_id) en ambos intentos.
        Http::assertSentCount(2);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === $this->sendUrl && cfAuthHeader($r) === 'Bearer ' . CF_ENV_TOKEN);
        Http::assertNotSent(fn (HttpRequest $r) => $r->url() !== $this->sendUrl);

        $log = cfLogged($this->logs, 'WHATSAPP_CREDENTIAL_FALLBACK');
        expect($log)->toHaveCount(1)->and($log[0])->toContain('"from":"panel"')->toContain('"to":"env"')->toContain("\"status\":{$status}");
    })->with([
        'HTTP 401' => [401, 190],
        'HTTP 403' => [403, 10],
        'token expirado (400, código 190)' => [400, 190],
    ]);

    it('el mensaje local queda con un único WAMID y sin cambios de estado de entrega', function () {
        $store = \App\Models\Store::factory()->create();
        $message = \App\Models\WhatsAppMessage::create([
            ...\App\Services\Conversations\ConversationContext::workshop($store)->attributes(),
            'customer_phone' => '573001112233', 'role' => 'assistant', 'content' => 'hola',
        ]);
        $this->behaviors = [CF_PANEL_TOKEN => Http::response(['error' => ['code' => 190]], 401), CF_ENV_TOKEN => cfMetaOk('wamid.unico')];

        expect(WhatsAppService::sendMessage('573001112233', 'hola', $message->id))->toBeTrue();

        $message->refresh();
        expect($message->wamid)->toBe('wamid.unico')
            ->and($message->delivery_status)->toBeNull()
            ->and(\App\Models\WhatsAppMessage::count())->toBe(1)
            ->and($this->calls)->toBe([CF_PANEL_TOKEN, CF_ENV_TOKEN]);
    });

    it('si el .env también es rechazado no hay un tercer intento', function () {
        $this->behaviors = [
            CF_PANEL_TOKEN => Http::response(['error' => ['code' => 190]], 401),
            CF_ENV_TOKEN => Http::response(['error' => ['code' => 190]], 401),
        ];

        expect(WhatsAppService::sendMessage('573001112233', 'hola', $this->messageId))->toBeFalse()
            ->and($this->calls)->toBe([CF_PANEL_TOKEN, CF_ENV_TOKEN])
            ->and(WhatsAppStatusTracker::getStatusForMessage($this->messageId))->toBe('failed')
            ->and(WhatsAppStatusTracker::getWamidForMessage($this->messageId))->toBeNull();
    });

    it('un Phone Number ID distinto en el .env impide el respaldo y se registra', function () {
        config(['services.whatsapp.phone_number_id' => '555000111222']);
        $this->behaviors = [CF_PANEL_TOKEN => Http::response(['error' => ['code' => 190]], 401), CF_ENV_TOKEN => cfMetaOk()];

        expect(WhatsAppService::sendMessage('573001112233', 'hola', $this->messageId))->toBeFalse()
            ->and($this->calls)->toBe([CF_PANEL_TOKEN])
            ->and(WhatsAppStatusTracker::getStatusForMessage($this->messageId))->toBe('failed');

        $log = cfLogged($this->logs, 'WHATSAPP_CREDENTIAL_FALLBACK_BLOCKED');
        expect($log)->toHaveCount(1)->and($log[0])->toContain('phone_number_id_mismatch');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '555000111222'));
    });

    it('un .env incompleto o con el mismo token tampoco activa el respaldo', function (array $env, string $reason) {
        config($env);
        $this->behaviors = [CF_PANEL_TOKEN => Http::response(['error' => ['code' => 190]], 401), CF_ENV_TOKEN => cfMetaOk()];

        expect(WhatsAppService::sendMessage('573001112233', 'hola'))->toBeFalse()
            ->and($this->calls)->toBe([CF_PANEL_TOKEN])
            ->and(cfLogged($this->logs, 'WHATSAPP_CREDENTIAL_FALLBACK_BLOCKED')[0])->toContain($reason);
    })->with([
        'sin token en .env' => [['services.whatsapp.access_token' => null], 'env_incomplete'],
        'mismo token' => [['services.whatsapp.access_token' => CF_PANEL_TOKEN], 'same_token'],
    ]);

    it('timeout, error de red, 429 y 5xx no activan el respaldo ni repiten el envío', function (Closure $failure) {
        $this->behaviors = [CF_PANEL_TOKEN => $failure, CF_ENV_TOKEN => cfMetaOk()];

        expect(WhatsAppService::sendMessage('573001112233', 'hola', $this->messageId))->toBeFalse()
            ->and($this->calls)->toBe([CF_PANEL_TOKEN])
            ->and(WhatsAppStatusTracker::getStatusForMessage($this->messageId))->toBe('failed')
            ->and(cfLogged($this->logs, 'WHATSAPP_CREDENTIAL_FALLBACK'))->toBe([]);
    })->with([
        'timeout' => [fn () => fn () => throw new ConnectionException('cURL error 28: Operation timed out')],
        'error de red' => [fn () => fn () => throw new ConnectionException('Could not resolve host')],
        '429' => [fn () => fn () => Http::response(['error' => ['message' => 'rate', 'code' => 130429]], 429)],
        'límite de tasa (400, código 4)' => [fn () => fn () => Http::response(['error' => ['message' => 'rate', 'code' => 4]], 400)],
        '500' => [fn () => fn () => Http::response(['error' => ['message' => 'boom', 'code' => 1]], 500)],
        '503' => [fn () => fn () => Http::response('down', 503)],
        '500 con código 190' => [fn () => fn () => Http::response(['error' => ['code' => 190]], 500)],
    ]);

    it('la siguiente operación vuelve a intentar primero con el panel', function () {
        $this->behaviors = [CF_PANEL_TOKEN => Http::response(['error' => ['code' => 190]], 401), CF_ENV_TOKEN => cfMetaOk('wamid.env')];
        expect(WhatsAppService::sendMessage('573001112233', 'uno'))->toBeTrue();

        $this->behaviors[CF_PANEL_TOKEN] = cfMetaOk('wamid.panel');
        $this->calls = [];

        expect(WhatsAppService::sendMessage('573001112233', 'dos', $this->messageId))->toBeTrue()
            ->and($this->calls)->toBe([CF_PANEL_TOKEN])
            ->and(WhatsAppStatusTracker::getWamidForMessage($this->messageId))->toBe('wamid.panel');
    });

    it('con el .env como fuente activa no hay segundo intento', function () {
        \App\Services\Platform\PlatformSettings::resetWhatsApp();
        $this->behaviors = [CF_ENV_TOKEN => Http::response(['error' => ['code' => 190]], 401)];

        expect(WhatsAppService::sendMessage('573001112233', 'hola'))->toBeFalse()
            ->and($this->calls)->toBe([CF_ENV_TOKEN]);
    });

    it('la descarga de media aplica la misma regla y usa el token que funcionó', function () {
        $this->behaviors = [
            CF_PANEL_TOKEN => Http::response(['error' => ['code' => 190]], 401),
            CF_ENV_TOKEN => fn (HttpRequest $r) => str_contains($r->url(), 'lookaside')
                ? Http::response('bytes', 200, ['Content-Type' => 'image/jpeg'])
                : Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1']),
        ];

        expect(WhatsAppService::downloadMedia('media-cf'))->not->toBeNull()
            ->and($this->calls)->toBe([CF_PANEL_TOKEN, CF_ENV_TOKEN, CF_ENV_TOKEN]);
    });

    it('la descarga de media no cambia de credencial ante una caída de Meta', function () {
        $this->behaviors = [CF_PANEL_TOKEN => Http::response('down', 503), CF_ENV_TOKEN => Http::response(['url' => 'x'])];

        expect(WhatsAppService::downloadMedia('media-cf'))->toBeNull()
            ->and($this->calls)->toBe([CF_PANEL_TOKEN]);
    });
});
