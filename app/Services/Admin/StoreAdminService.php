<?php

namespace App\Services\Admin;

use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\User;
use App\Services\Registration\RegistrationApprovalNotifier;
use App\Services\Registration\WorkshopActivationNotifier;
use Illuminate\Support\Facades\DB;

/**
 * Única vía para cambiar el estado y la revisión de un taller. Cada
 * operación valida su transición, se ejecuta en una transacción con el
 * taller bloqueado y registra su evento de auditoría.
 *
 * Transiciones:
 *   createByAdmin             → pending + approved
 *   approve   (review NULL)   → mismo estado + approved (no habilita)
 *   reject    pending, NULL   → inactive + rejected (terminal)
 *   grantDemo pending|inactive, aprobado → demo (motivo obligatorio)
 *   enable    pending|inactive|demo, aprobado, con suscripción vigente validada → active
 *   deactivate active|demo|pending aprobado → inactive (motivo obligatorio)
 */
class StoreAdminService
{
    /** Alta desde el panel: el superadmin acepta el registro al crearlo; el taller no opera. */
    public function createByAdmin(array $attributes, User $actor): Store
    {
        unset($attributes['status'], $attributes['review_decision'], $attributes['reviewed_at'], $attributes['reviewed_by_user_id']);

        return AuditedWrite::run(AuditedWrite::STORE, fn () => DB::transaction(function () use ($attributes, $actor) {
            $store = new Store($attributes);
            $store->forceFill([
                'status' => Store::STATUS_PENDING,
                'review_decision' => Store::REVIEW_APPROVED,
                'reviewed_at' => now(),
                'reviewed_by_user_id' => $actor->id,
            ])->save();

            StoreAuditEvent::record($store->id, StoreAuditEvent::SUBJECT_STORE, $store->id, StoreAuditEvent::STORE_REGISTERED,
                null, ['name' => $store->name, 'status' => Store::STATUS_PENDING], null, $actor);
            StoreAuditEvent::record($store->id, StoreAuditEvent::SUBJECT_STORE, $store->id, StoreAuditEvent::STORE_APPROVED,
                ['status' => Store::STATUS_PENDING, 'review_decision' => null], $store->auditSnapshot(), null, $actor);

            return $store;
        }));
    }

    /**
     * Acepta el registro. No cambia el estado: un taller pendiente sigue sin
     * operar hasta tener una suscripción pagada (enable) o un demo explícito.
     * Para un taller histórico (sin revisión y no pendiente) el motivo es obligatorio.
     */
    public function approve(Store $store, User $actor, ?string $reason = null, string $source = StoreAuditEvent::SOURCE_PANEL): Store
    {
        $approved = $this->transition($store, $actor, $source, $reason, function (Store $locked) use (&$reason) {
            if ($locked->review_decision !== null) {
                throw new AdminActionException('El registro de este taller ya fue revisado.');
            }

            $legacy = ! $locked->isPending();
            if ($legacy) {
                $reason = $this->requireReason($reason, 'Indique el motivo de la regularización del taller histórico.');
            }

            $locked->forceFill([
                'review_decision' => Store::REVIEW_APPROVED,
                'reviewed_at' => now(),
            ]);

            return [StoreAuditEvent::STORE_APPROVED, ['legacy' => $legacy], $reason];
        });

        // Aviso al solicitante (solo registros por WhatsApp), después del
        // commit; nunca revierte ni condiciona la aprobación.
        DB::afterCommit(fn () => app(RegistrationApprovalNotifier::class)->notify($approved));

        return $approved;
    }

    /** Rechaza una solicitud pendiente. Terminal; no bloquea el teléfono para un nuevo registro. */
    public function reject(Store $store, User $actor, ?string $reason, string $source = StoreAuditEvent::SOURCE_PANEL): Store
    {
        $reason = $this->requireReason($reason, 'Indique el motivo del rechazo.');

        return $this->transition($store, $actor, $source, $reason, function (Store $locked) {
            if (! $locked->isPending() || $locked->review_decision !== null) {
                throw new AdminActionException('Solo se rechaza una solicitud pendiente de revisión.');
            }

            $locked->forceFill([
                'status' => Store::STATUS_INACTIVE,
                'review_decision' => Store::REVIEW_REJECTED,
                'reviewed_at' => now(),
            ]);

            return [StoreAuditEvent::STORE_REJECTED, []];
        });
    }

    /** Concede demo (opera sin pago). Solo por decisión explícita del superadmin. */
    public function grantDemo(Store $store, User $actor, ?string $reason, string $source = StoreAuditEvent::SOURCE_PANEL): Store
    {
        $reason = $this->requireReason($reason, 'Indique el motivo para conceder demo.');
        $wasOperable = WorkshopActivationNotifier::operable($store);

        return WorkshopActivationNotifier::afterCommit($wasOperable, $this->transition($store, $actor, $source, $reason, function (Store $locked) {
            $this->assertApproved($locked);

            if (! in_array($locked->status, [Store::STATUS_PENDING, Store::STATUS_INACTIVE], true)) {
                throw new AdminActionException('Solo un taller pendiente o inactivo puede pasar a demo.');
            }

            $locked->status = Store::STATUS_DEMO;

            return [StoreAuditEvent::STORE_DEMO_GRANTED, []];
        }));
    }

    /** Habilita (active). Exige suscripción vigente respaldada por un pago validado. */
    public function enable(Store $store, User $actor, ?string $reason = null, string $source = StoreAuditEvent::SOURCE_PANEL): Store
    {
        $wasOperable = WorkshopActivationNotifier::operable($store);

        return WorkshopActivationNotifier::afterCommit($wasOperable, $this->transition($store, $actor, $source, $reason, function (Store $locked) {
            $this->assertApproved($locked);

            if (! in_array($locked->status, [Store::STATUS_PENDING, Store::STATUS_INACTIVE, Store::STATUS_DEMO], true)) {
                throw new AdminActionException('El taller ya está activo.');
            }

            if (! $locked->hasValidatedSubscription()) {
                throw new AdminActionException('El taller no tiene una suscripción vigente con pago validado.');
            }

            $locked->status = Store::STATUS_ACTIVE;

            return [StoreAuditEvent::STORE_STATUS_CHANGED, []];
        }));
    }


    /** Desactiva. No toca suscripciones ni encargados. */
    public function deactivate(Store $store, User $actor, ?string $reason, string $source = StoreAuditEvent::SOURCE_PANEL): Store
    {
        $reason = $this->requireReason($reason, 'Indique el motivo de la desactivación.');

        return $this->transition($store, $actor, $source, $reason, function (Store $locked) {
            $allowed = in_array($locked->status, [Store::STATUS_ACTIVE, Store::STATUS_DEMO], true)
                || ($locked->isPending() && $locked->isApproved());

            if (! $allowed) {
                throw new AdminActionException($locked->isPending()
                    ? 'Una solicitud sin revisar se rechaza, no se desactiva.'
                    : 'El taller ya está inactivo.');
            }

            $locked->status = Store::STATUS_INACTIVE;

            return [StoreAuditEvent::STORE_DEACTIVATED, []];
        });
    }

    /**
     * @param  callable(Store): array  $apply  Valida y aplica el cambio; devuelve [acción, datos extra de "after", motivo opcional].
     *                                       Los campos reviewed_* registran al autor (reviewed_by_user_id).
     */
    private function transition(Store $store, User $actor, string $source, ?string $reason, callable $apply): Store
    {
        AuditedWrite::run(AuditedWrite::STORE, fn () => DB::transaction(function () use ($store, $actor, $source, &$reason, $apply) {
            $locked = Store::whereKey($store->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isRejected()) {
                throw new AdminActionException('El registro de este taller fue rechazado; una nueva solicitud crea otro taller.');
            }

            $before = $locked->auditSnapshot();
            $result = $apply($locked);
            [$action, $extra] = $result;
            $reason = $result[2] ?? $reason;

            if ($locked->isDirty('reviewed_at')) {
                $locked->reviewed_by_user_id = $actor->id;
            }

            $locked->save();

            StoreAuditEvent::record($locked->id, StoreAuditEvent::SUBJECT_STORE, $locked->id, $action,
                $before, [...$locked->auditSnapshot(), ...$extra], $reason, $actor, $source);
        }));

        return $store->refresh();
    }

    private function assertApproved(Store $store): void
    {
        if (! $store->isApproved()) {
            throw new AdminActionException('Primero apruebe el registro del taller.');
        }
    }

    private function requireReason(?string $reason, string $message): string
    {
        $reason = trim((string) $reason);

        if ($reason === '') {
            throw new AdminActionException($message);
        }

        return $reason;
    }
}
