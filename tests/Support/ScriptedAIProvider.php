<?php

namespace Tests\Support;

use App\Services\AI\Providers\AIProviderException;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\AI\Providers\AIResponse;

/**
 * Proveedor de IA para tests: devuelve respuestas (o lanza fallos) en el
 * orden programado y registra cada llamada (mensajes y tools recibidas).
 */
class ScriptedAIProvider implements AIProviderInterface
{
    /** @var array<int, array{messages: array, tools: array}> */
    public array $calls = [];

    /** @var array<int, AIResponse|AIProviderException> */
    private array $script;

    public function __construct(private readonly string $providerName = 'scripted', AIResponse|AIProviderException ...$script)
    {
        $this->script = $script;
    }

    public function name(): string
    {
        return $this->providerName;
    }

    public function chat(array $messages, array $tools = []): AIResponse
    {
        $this->calls[] = ['messages' => $messages, 'tools' => $tools];

        $next = array_shift($this->script)
            ?? throw new \LogicException("ScriptedAIProvider [{$this->providerName}] sin más respuestas programadas.");

        if ($next instanceof AIProviderException) {
            throw $next;
        }

        return $next;
    }

    // --- helpers para armar guiones -----------------------------------

    public static function text(string $content, string $provider = 'scripted'): AIResponse
    {
        return new AIResponse($content, [], $provider);
    }

    public static function tool(string $name, array $arguments = [], string $id = 'call_1', string $provider = 'scripted'): AIResponse
    {
        return new AIResponse(null, [['id' => $id, 'name' => $name, 'arguments' => json_encode($arguments)]], $provider);
    }

    public static function failure(string $reason = AIProviderException::TIMEOUT, string $provider = 'scripted'): AIProviderException
    {
        return new AIProviderException($reason, "fallo simulado: {$reason}", $provider);
    }
}
