<?php

namespace App\Services\AI\Providers;

/**
 * Respuesta normalizada de un proveedor: texto final y/o llamadas a tools.
 */
final class AIResponse
{
    /**
     * @param  array<int, array{id: string, name: string, arguments: string}>  $toolCalls
     *         `arguments` es el JSON tal como lo envió el modelo (se valida al ejecutar).
     */
    public function __construct(
        public readonly ?string $content,
        public readonly array $toolCalls = [],
        public readonly string $provider = '',
    ) {}

    public function hasToolCalls(): bool
    {
        return $this->toolCalls !== [];
    }

    /** Mensaje `assistant` para devolver al historial en formato OpenAI. */
    public function toAssistantMessage(): array
    {
        $message = ['role' => 'assistant', 'content' => $this->content];

        if ($this->hasToolCalls()) {
            $message['tool_calls'] = array_map(fn (array $call) => [
                'id' => $call['id'],
                'type' => 'function',
                'function' => ['name' => $call['name'], 'arguments' => $call['arguments']],
            ], $this->toolCalls);
        }

        return $message;
    }
}
