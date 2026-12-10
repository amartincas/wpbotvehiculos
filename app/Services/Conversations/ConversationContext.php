<?php

namespace App\Services\Conversations;

use App\Models\Store;

/**
 * Contexto en el que un teléfono conversa con la plataforma:
 * - workshop: como personal de un taller concreto (store_id),
 * - owner: como propietario registrado,
 * - guest: contacto sin registro.
 *
 * Es solo una etiqueta de alcance (historial, conversación, agente). Que un
 * teléfono PUEDA usar un contexto lo decide IdentityService; nunca la IA ni
 * el valor recibido de WhatsApp.
 */
final class ConversationContext
{
    public const WORKSHOP = 'workshop';
    public const OWNER = 'owner';
    public const GUEST = 'guest';

    private function __construct(
        public readonly string $type,
        public readonly ?int $storeId = null,
        public readonly ?string $storeName = null,
    ) {}

    public static function workshop(Store|int $store): self
    {
        return $store instanceof Store
            ? new self(self::WORKSHOP, $store->id, $store->name)
            : new self(self::WORKSHOP, $store);
    }

    public static function owner(): self
    {
        return new self(self::OWNER);
    }

    public static function guest(): self
    {
        return new self(self::GUEST);
    }

    /** Clave estable: 'store:{id}' | 'owner' | 'guest'. */
    public function key(): string
    {
        return $this->type === self::WORKSHOP ? "store:{$this->storeId}" : $this->type;
    }

    public function isWorkshop(): bool
    {
        return $this->type === self::WORKSHOP;
    }

    /** Texto para el menú de selección. */
    public function label(): string
    {
        return match ($this->type) {
            self::WORKSHOP => 'Taller: ' . ($this->storeName ?? "#{$this->storeId}"),
            self::OWNER => 'Mis vehículos (propietario)',
            default => 'Contacto',
        };
    }

    /** Atributos para conversaciones y mensajes. */
    public function attributes(): array
    {
        return [
            'context_type' => $this->type,
            'context_key' => $this->key(),
            'store_id' => $this->storeId,
        ];
    }
}
