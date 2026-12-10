<?php

/*
 * Agente conversacional genérico (reemplazo transitorio del agente de
 * pedidos): la IA solo redacta, sin tools ni acceso a datos. Recibe el
 * contexto ya resuelto y autorizado en backend.
 */

use App\Models\Store;
use App\Services\AI\Agent\ConversationAgent;
use App\Services\AI\Providers\AIProviderException;
use App\Services\Conversations\ConversationContext;
use Tests\Support\ScriptedAIProvider;

it('envía instrucciones del taller, historial y mensaje actual, sin ofrecer tools', function () {
    $store = Store::factory()->create(['name' => 'Taller Central', 'system_prompt' => 'Responde con usted.']);
    $provider = new ScriptedAIProvider('openai', ScriptedAIProvider::text('  Buenos días  ', 'openai'));

    $reply = (new ConversationAgent($provider))->reply(ConversationContext::workshop($store), '573001112233', [
        ['role' => 'user', 'content' => 'hola'],
        ['role' => 'assistant', 'content' => '¿En qué le ayudo?'],
    ], 'tengo una pregunta');

    $messages = $provider->calls[0]['messages'];

    expect($reply->text)->toBe('Buenos días')
        ->and($reply->provider)->toBe('openai')
        ->and($reply->toolCalls)->toBe([])
        ->and($provider->calls)->toHaveCount(1)
        ->and($provider->calls[0]['tools'])->toBe([])
        ->and($messages[0]['role'])->toBe('system')
        ->and($messages[0]['content'])->toContain('Taller Central')
        ->and($messages[0]['content'])->toContain('Responde con usted.')
        ->and(array_slice($messages, 1))->toBe([
            ['role' => 'user', 'content' => 'hola'],
            ['role' => 'assistant', 'content' => '¿En qué le ayudo?'],
            ['role' => 'user', 'content' => 'tengo una pregunta'],
        ]);
});

it('en contexto propietario o sin registro no incluye instrucciones de ningún taller', function (string $type) {
    Store::factory()->create(['name' => 'Taller Secreto', 'system_prompt' => 'Instrucción privada del taller.']);
    $provider = new ScriptedAIProvider('openai', ScriptedAIProvider::text('ok', 'openai'));
    $context = $type === 'owner' ? ConversationContext::owner() : ConversationContext::guest();

    (new ConversationAgent($provider))->reply($context, '573001112233', [], 'hola');

    $system = $provider->calls[0]['messages'][0]['content'];

    expect($system)->not->toContain('Taller Secreto')
        ->and($system)->not->toContain('Instrucción privada del taller.')
        ->and($system)->toContain($type === 'owner' ? 'propietario' : 'no está registrado')
        ->and($system)->toContain('CAMBIAR');
})->with(['owner', 'guest']);

it('propaga el fallo del proveedor para que el job responda con el aviso de respaldo', function () {
    $store = Store::factory()->create();
    $provider = new ScriptedAIProvider('openai', ScriptedAIProvider::failure());

    expect(fn () => (new ConversationAgent($provider))->reply(ConversationContext::workshop($store), '573001112233', [], 'hola'))
        ->toThrow(AIProviderException::class);
});
