<?php

namespace App\Services\Workshop;

use App\Models\Store;
use App\Models\StoreManager;
use App\Models\User;
use App\Models\WorkOrder;

/**
 * Quién actúa sobre una orden: personal del taller por WhatsApp (contexto
 * de taller ya autorizado en backend) o usuario del panel. El taller lo fija
 * el sistema; nunca la IA.
 */
final class WorkOrderActor
{
    private function __construct(
        public readonly Store $store,
        public readonly string $channel,
        public readonly ?StoreManager $manager = null,
        public readonly ?User $user = null,
        public readonly ?string $reference = null,
    ) {}

    public static function whatsapp(StoreManager $manager, ?string $wamid = null): self
    {
        return new self($manager->store, WorkOrder::SOURCE_WHATSAPP, manager: $manager, reference: $wamid);
    }

    public static function panel(Store $store, User $user): self
    {
        return new self($store, WorkOrder::SOURCE_PANEL, user: $user);
    }

    /** Mismo actor con otra referencia de idempotencia (p. ej. "draft:{id}"). */
    public function withReference(?string $reference): self
    {
        return new self($this->store, $this->channel, $this->manager, $this->user, $reference);
    }

    public function isWhatsapp(): bool
    {
        return $this->channel === WorkOrder::SOURCE_WHATSAPP;
    }

    /** Superadministrador del panel (único autorizado a corregir órdenes finalizadas). */
    public function isSuperAdmin(): bool
    {
        return (bool) $this->user?->is_super_admin;
    }

    /** Atribución para revisiones y declaraciones. */
    public function attribution(string $managerKey, string $userKey): array
    {
        return [$managerKey => $this->manager?->id, $userKey => $this->user?->id];
    }
}
