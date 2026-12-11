<?php

use App\Models\WhatsAppPlatformSetting;
use App\Services\AI\Providers\AIProviderException;
use App\Services\AI\Providers\AIProviderFactory;
use App\Services\AI\Providers\FallbackAIProvider;
use App\Services\AI\Providers\OpenAICompatibleProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\ScriptedAIProvider;

function openAiReply(array $message): array
{
    return ['choices' => [['message' => $message]]];
}

describe('OpenAICompatibleProvider', function () {
    beforeEach(function () {
        $this->provider = new OpenAICompatibleProvider('openai', 'https://api.openai.test/v1', 'sk-test', 'gpt-test', 5);
    });

    it('envía modelo, mensajes y tools y normaliza las tool calls', function () {
        Http::fake(['api.openai.test/*' => Http::response(openAiReply([
            'role' => 'assistant',
            'content' => null,
            'tool_calls' => [['id' => 'call_9', 'type' => 'function', 'function' => ['name' => 'set_cart', 'arguments' => '{"items":[]}']]],
        ]))]);

        $response = $this->provider->chat([['role' => 'user', 'content' => 'hola']], [['type' => 'function', 'function' => ['name' => 'set_cart']]]);

        expect($response->toolCalls)->toBe([['id' => 'call_9', 'name' => 'set_cart', 'arguments' => '{"items":[]}']])
            ->and($response->provider)->toBe('openai');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.openai.test/v1/chat/completions'
            && $r['model'] === 'gpt-test'
            && $r['tools'][0]['function']['name'] === 'set_cart'
            && $r->hasHeader('Authorization', 'Bearer sk-test'));
    });

    it('devuelve texto cuando no hay tool calls', function () {
        Http::fake(['api.openai.test/*' => Http::response(openAiReply(['role' => 'assistant', 'content' => '¡Hola!']))]);

        expect($this->provider->chat([['role' => 'user', 'content' => 'hola']])->content)->toBe('¡Hola!');
    });

    it('lanza AIProviderException ante error HTTP, timeout o respuesta inválida', function (callable $fake, string $reason) {
        Http::fake(['api.openai.test/*' => $fake]);

        try {
            $this->provider->chat([['role' => 'user', 'content' => 'hola']]);
            $this->fail('debió lanzar');
        } catch (AIProviderException $e) {
            expect($e->reason)->toBe($reason)->and($e->provider)->toBe('openai');
        }
    })->with([
        'http 500' => [fn () => Http::response('boom', 500), AIProviderException::HTTP_ERROR],
        'rate limit' => [fn () => Http::response('slow down', 429), AIProviderException::HTTP_ERROR],
        'timeout' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out'), AIProviderException::TIMEOUT],
        'conexión' => [fn () => throw new ConnectionException('Could not resolve host'), AIProviderException::CONNECTION],
        'sin choices' => [fn () => Http::response(['foo' => 'bar']), AIProviderException::INVALID_RESPONSE],
        'vacía' => [fn () => Http::response(openAiReply(['role' => 'assistant', 'content' => ''])), AIProviderException::INVALID_RESPONSE],
    ]);
});

describe('FallbackAIProvider', function () {
    it('usa el proveedor primario cuando responde', function () {
        $primary = new ScriptedAIProvider('openai', ScriptedAIProvider::text('desde primario'));
        $fallback = new ScriptedAIProvider('xai');

        $response = (new FallbackAIProvider($primary, $fallback))->chat([['role' => 'user', 'content' => 'hola']]);

        expect($response->content)->toBe('desde primario')
            ->and($fallback->calls)->toBe([]);
    });

    it('usa el fallback con la misma conversación si el primario falla y registra el motivo', function () {
        Log::spy();
        $primary = new ScriptedAIProvider('openai', ScriptedAIProvider::failure(AIProviderException::TIMEOUT, 'openai'));
        $fallback = new ScriptedAIProvider('xai', ScriptedAIProvider::text('desde fallback', 'xai'));
        $messages = [['role' => 'system', 'content' => 'ctx'], ['role' => 'user', 'content' => 'hola']];
        $tools = [['type' => 'function', 'function' => ['name' => 'set_cart']]];

        $response = (new FallbackAIProvider($primary, $fallback))->chat($messages, $tools);

        expect($response->content)->toBe('desde fallback')
            ->and($fallback->calls[0])->toBe(['messages' => $messages, 'tools' => $tools]);
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx = []) => $msg === 'AI_PROVIDER_FAILED' && $ctx['reason'] === 'timeout' && $ctx['provider'] === 'openai');
    });

    it('lanza ALL_FAILED si ambos proveedores fallan', function () {
        $provider = new FallbackAIProvider(
            new ScriptedAIProvider('openai', ScriptedAIProvider::failure(AIProviderException::HTTP_ERROR)),
            new ScriptedAIProvider('xai', ScriptedAIProvider::failure(AIProviderException::CONNECTION)),
        );

        expect(fn () => $provider->chat([['role' => 'user', 'content' => 'hola']]))
            ->toThrow(fn (AIProviderException $e) => expect($e->reason)->toBe(AIProviderException::ALL_FAILED));
    });

    it('sin proveedores falla al usarse, no al construirse', function () {
        $provider = new FallbackAIProvider();

        expect(fn () => $provider->chat([]))
            ->toThrow(fn (AIProviderException $e) => expect($e->reason)->toBe(AIProviderException::NOT_CONFIGURED));
    });
});

describe('AIProviderFactory', function () {
    it('arma primario y fallback (ambos OpenAI) desde la configuración', function () {
        config([
            'ai.providers.openai.base_url' => 'https://api.openai.test/v1',
            'ai.agent.primary' => ['name' => 'openai', 'base_url' => 'https://api.openai.test/v1', 'api_key' => 'k1', 'model' => 'm1', 'timeout' => 5],
            'ai.agent.fallback' => ['name' => 'openai', 'base_url' => 'https://api.openai.test/v1', 'api_key' => 'k2', 'model' => 'm2', 'timeout' => 5],
        ]);

        expect(AIProviderFactory::make()->name())->toBe('openai>openai');
    });

    it('sin fallback configurado usa solo el primario; la key puede venir del panel de plataforma', function () {
        config([
            'ai.providers.openai.base_url' => 'https://api.openai.test/v1',
            'ai.agent.primary' => ['name' => 'openai', 'base_url' => 'https://api.openai.test/v1', 'api_key' => null, 'model' => 'gpt-4o-mini', 'timeout' => 5],
            'ai.agent.fallback' => ['name' => 'xai', 'base_url' => 'https://api.x.test/v1', 'api_key' => null, 'model' => null],
        ]);
        WhatsAppPlatformSetting::current()->update(['ai_provider' => 'openai', 'ai_model' => 'gpt-4o', 'ai_api_key' => 'sk-panel']);

        Http::fake(['api.openai.test/*' => Http::response(openAiReply(['role' => 'assistant', 'content' => 'ok']))]);
        $provider = AIProviderFactory::make();

        expect($provider->name())->toBe('openai');
        $provider->chat([['role' => 'user', 'content' => 'hola']]);
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer sk-panel') && $r['model'] === 'gpt-4o');
    });
});
