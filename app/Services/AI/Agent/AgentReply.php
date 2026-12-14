<?php

namespace App\Services\AI\Agent;

final class AgentReply
{
    /**
     * @param  array<int, array{tool: string, ok: bool, error: ?string}>  $toolCalls
     * @param  bool  $silent  la respuesta ya la entregó una tool: el texto no se envía
     */
    public function __construct(
        public readonly string $text,
        public readonly array $toolCalls = [],
        public readonly string $provider = '',
        public readonly bool $silent = false,
    ) {}
}
