<?php

namespace App\Services\AI\Agent;

final class AgentReply
{
    /**
     * @param  array<int, array{tool: string, ok: bool, error: ?string}>  $toolCalls
     */
    public function __construct(
        public readonly string $text,
        public readonly array $toolCalls = [],
        public readonly string $provider = '',
    ) {}
}
