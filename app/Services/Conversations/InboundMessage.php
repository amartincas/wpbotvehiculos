<?php

namespace App\Services\Conversations;

/**
 * Mensaje entrante normalizado (lo que el job necesita para procesarlo).
 * Serializable para guardarlo en espera mientras se elige el contexto.
 */
final class InboundMessage
{
    public function __construct(
        public readonly ?string $body,
        public readonly ?string $type = 'text',
        public readonly ?string $mediaId = null,
        public readonly ?string $wamid = null,
        public readonly ?string $replyId = null,
    ) {}

    /** Respuesta a un menú de selección de contexto (id "ctx:<clave>"). */
    public function selectedContextKey(): ?string
    {
        return $this->replyId !== null && str_starts_with($this->replyId, ContextMenu::ID_PREFIX)
            ? substr($this->replyId, strlen(ContextMenu::ID_PREFIX))
            : null;
    }

    public function isAudio(): bool
    {
        return in_array($this->type, ['audio', 'voice'], true);
    }

    public function toArray(): array
    {
        return [
            'body' => $this->body,
            'type' => $this->type,
            'media_id' => $this->mediaId,
            'wamid' => $this->wamid,
            'reply_id' => $this->replyId,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self($data['body'] ?? null, $data['type'] ?? 'text', $data['media_id'] ?? null, $data['wamid'] ?? null, $data['reply_id'] ?? null);
    }
}
