<?php

namespace App\Services\AI\Providers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Proveedor sobre la API de Chat Completions de OpenAI (o cualquier endpoint
 * compatible: xAI/Grok, Gemini OpenAI-compatible, etc.) con function calling.
 */
class OpenAICompatibleProvider implements AIProviderInterface
{
    public function __construct(
        private readonly string $name,
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $model,
        private readonly int $timeout = 25,
        private readonly float $temperature = 0.3,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function chat(array $messages, array $tools = []): AIResponse
    {
        $payload = [
            'model' => $this->model,
            'messages' => $messages,
            'temperature' => $this->temperature,
        ];

        if ($tools !== []) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        try {
            $response = Http::withToken($this->apiKey)
                ->acceptJson()
                ->timeout($this->timeout)
                ->post(rtrim($this->baseUrl, '/') . '/chat/completions', $payload);
        } catch (ConnectionException $e) {
            $reason = str_contains(strtolower($e->getMessage()), 'timed out')
                ? AIProviderException::TIMEOUT
                : AIProviderException::CONNECTION;

            throw new AIProviderException($reason, $e->getMessage(), $this->name, $e);
        }

        if ($response->failed()) {
            throw new AIProviderException(
                AIProviderException::HTTP_ERROR,
                "HTTP {$response->status()}: " . mb_substr($response->body(), 0, 500),
                $this->name
            );
        }

        $message = $response->json('choices.0.message');

        if (!is_array($message)) {
            throw new AIProviderException(AIProviderException::INVALID_RESPONSE, 'Respuesta sin choices.0.message', $this->name);
        }

        $toolCalls = [];
        foreach ($message['tool_calls'] ?? [] as $call) {
            $name = $call['function']['name'] ?? null;

            if (!$name) {
                continue;
            }

            $arguments = $call['function']['arguments'] ?? '{}';

            $toolCalls[] = [
                'id' => (string) ($call['id'] ?? uniqid('call_')),
                'name' => (string) $name,
                'arguments' => is_string($arguments) ? $arguments : json_encode($arguments),
            ];
        }

        $content = $message['content'] ?? null;

        if ($toolCalls === [] && blank($content)) {
            throw new AIProviderException(AIProviderException::INVALID_RESPONSE, 'Respuesta vacía (sin texto ni tool calls)', $this->name);
        }

        return new AIResponse(is_string($content) ? $content : null, $toolCalls, $this->name);
    }
}
