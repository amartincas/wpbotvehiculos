<?php

namespace App\Services\AI\Providers;

/**
 * Proveedor de IA con function calling.
 *
 * Los mensajes y las tools usan el formato de Chat Completions de OpenAI
 * (role/content, tool_calls, role=tool), que es la lingua franca entre
 * proveedores: así una conversación puede continuar en otro proveedor sin
 * transformarla.
 */
interface AIProviderInterface
{
    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<int, array<string, mixed>>  $tools  definiciones {type: function, function: {...}}
     *
     * @throws AIProviderException  si el proveedor no responde o responde con error
     */
    public function chat(array $messages, array $tools = []): AIResponse;

    /** Nombre para logs (p. ej. "openai", "xai"). */
    public function name(): string;
}
