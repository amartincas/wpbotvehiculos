<?php

namespace App\Services\Billing;

use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\StoreSubscription;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Admin\AdminActionException;
use App\Services\Admin\AuditedWrite;
use App\Services\Admin\StoreAdminService;
use App\Services\Registration\WorkshopActivationNotifier;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Pagos y suscripciones de talleres (pago manual, sin pasarela).
 *
 * - Plan → pago recibido (copia del plan) → pago validado → activación:
 *   el periodo se calcula al activar, nunca se escribe a mano.
 * - Un pago validado respalda exactamente una suscripción.
 * - Inicio = max(hoy 00:00 en la zona de facturación, fin de la última
 *   suscripción activa vigente o futura): renovación anticipada contigua,
 *   sin solapamiento y sin fechas retroactivas.
 * - Fechas guardadas en UTC; cálculos en subscriptions.billing_timezone.
 *   Vencimiento exclusivo: [starts_at, ends_at).
 */
class SubscriptionService
{
    public function __construct(private StoreAdminService $stores)
    {
    }

    public static function billingTimezone(): string
    {
        return (string) config('subscriptions.billing_timezone', 'America/Bogota');
    }

    /** Planes habilitados: código => configuración. */
    public static function enabledPlans(): array
    {
        return array_filter((array) config('subscriptions.plans', []), fn (array $plan) => ($plan['enabled'] ?? false) === true);
    }

    public static function paymentMethods(): array
    {
        return (array) config('subscriptions.payment_methods', []);
    }

    /** Fin exclusivo del periodo: inicio + duración, calculado en la zona de facturación, devuelto en UTC. */
    public static function periodEnd(CarbonInterface $start, int $durationValue, string $durationUnit): CarbonImmutable
    {
        $local = CarbonImmutable::instance($start)->setTimezone(self::billingTimezone());

        $end = match ($durationUnit) {
            'day' => $local->addDays($durationValue),
            'month' => $local->addMonthsNoOverflow($durationValue),
            default => throw new AdminActionException("Unidad de duración desconocida: {$durationUnit}."),
        };

        return $end->utc();
    }

    /**
     * Instante en la zona de la app (APP_TIMEZONE, UTC en producción) para
     * guardarlo: Eloquent formatea la fecha sin convertir su zona.
     */
    public static function forStorage(CarbonInterface $instant): CarbonImmutable
    {
        return CarbonImmutable::instance($instant)->setTimezone((string) config('app.timezone'));
    }

    /** Fecha (Y-m-d) de la zona de facturación a las 00:00, en UTC. */
    public static function billingDateToUtc(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, self::billingTimezone())->startOfDay()->utc();
    }

    /** Inicio que tendría una activación ahora. */
    public function nextStart(Store $store): CarbonImmutable
    {
        $today = CarbonImmutable::now(self::billingTimezone())->startOfDay()->utc();

        $latestEnd = StoreSubscription::where('store_id', $store->id)
            ->where('status', StoreSubscription::STATUS_ACTIVE)
            ->where('ends_at', '>', now())
            ->max('ends_at');

        if ($latestEnd === null) {
            return $today;
        }

        $latestEnd = CarbonImmutable::parse($latestEnd, (string) config('app.timezone'))->utc();

        return $latestEnd->greaterThan($today) ? $latestEnd : $today;
    }

    /**
     * Registra un pago recibido con la copia del plan.
     *
     * Con receipt_id, el pago se registra DESDE ese comprobante de WhatsApp:
     * debe ser de este taller y estar pendiente; queda vinculado en la misma
     * transacción. El pago nace igualmente en estado recibido (sin validar).
     *
     * @param  array{plan_code: string, amount: mixed, currency?: ?string, method: string, reference?: ?string, received_at: mixed, notes?: ?string, replaces_payment_id?: ?int, receipt_id?: ?int}  $data
     */
    public function recordPayment(Store $store, array $data, User $actor, bool $confirmDuplicate = false): SubscriptionPayment
    {
        if ($store->isRejected()) {
            throw new AdminActionException('El registro de este taller fue rechazado: no admite pagos.');
        }

        $planCode = (string) ($data['plan_code'] ?? '');
        $plan = self::enabledPlans()[$planCode] ?? null;
        if ($plan === null) {
            throw new AdminActionException('El plan elegido no existe o no está habilitado.');
        }

        $amount = trim((string) ($data['amount'] ?? ''));
        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount) || (float) $amount <= 0) {
            throw new AdminActionException('El monto debe ser un número mayor que cero, con hasta dos decimales.');
        }

        $currency = strtoupper(trim((string) ($data['currency'] ?? '')) ?: (string) config('subscriptions.default_currency', 'COP'));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new AdminActionException('La moneda debe ser un código de tres letras (por ejemplo, COP).');
        }

        $method = (string) ($data['method'] ?? '');
        if (! array_key_exists($method, self::paymentMethods())) {
            throw new AdminActionException('Método de pago no válido.');
        }

        $reference = SubscriptionPayment::normalizeReference($data['reference'] ?? null);
        if ($reference === null && in_array($method, (array) config('subscriptions.methods_requiring_reference', []), true)) {
            throw new AdminActionException('Este método de pago exige la referencia bancaria.');
        }
        if (SubscriptionPayment::looksLikeCardNumber($reference)) {
            throw new AdminActionException('La referencia parece un número de tarjeta. No registre datos de tarjetas: use la referencia de la transacción.');
        }

        try {
            $receivedAt = CarbonImmutable::parse($data['received_at'] ?? '', self::billingTimezone())->startOfDay();
        } catch (\Throwable) {
            throw new AdminActionException('La fecha de recepción no es válida.');
        }
        if ($receivedAt->toDateString() > CarbonImmutable::now(self::billingTimezone())->toDateString()) {
            throw new AdminActionException('La fecha de recepción no puede ser futura.');
        }

        $replacesId = $data['replaces_payment_id'] ?? null;
        if ($replacesId !== null) {
            $replaced = SubscriptionPayment::where('store_id', $store->id)->find($replacesId);
            if (! $replaced || ! $replaced->isRejected()) {
                throw new AdminActionException('El pago reemplazado debe ser un pago rechazado del mismo taller.');
            }
        }

        if ($reference !== null && $this->referenceTaken($store->id, $method, $reference)) {
            throw new AdminActionException('Ya existe un pago vigente de este taller con el mismo método y referencia.');
        }

        $possibleDuplicate = $reference === null && SubscriptionPayment::where('store_id', $store->id)
            ->where('status', '!=', SubscriptionPayment::STATUS_REJECTED)
            ->where('amount', $amount)
            ->whereDate('received_at', $receivedAt->toDateString())
            ->exists();

        if ($possibleDuplicate && ! $confirmDuplicate) {
            throw new DuplicatePaymentWarning('Ya hay un pago sin referencia del mismo monto y fecha. Confirme que no es un duplicado para continuar.');
        }

        $receiptId = filled($data['receipt_id'] ?? null) ? (int) $data['receipt_id'] : null;

        try {
            return AuditedWrite::run(AuditedWrite::PAYMENT, fn () => DB::transaction(function () use ($store, $actor, $plan, $planCode, $amount, $currency, $method, $reference, $receivedAt, $data, $replacesId, $possibleDuplicate, $receiptId) {
                $receipt = $receiptId !== null ? app(PaymentReceiptService::class)->lockPendingFor($store, $receiptId) : null;

                $payment = SubscriptionPayment::create([
                    'store_id' => $store->id,
                    'plan_code' => $planCode,
                    'duration_value' => (int) $plan['duration_value'],
                    'duration_unit' => (string) $plan['duration_unit'],
                    'amount' => $amount,
                    'currency' => $currency,
                    'method' => $method,
                    'reference' => $reference,
                    'received_at' => $receivedAt->toDateString(),
                    'replaces_payment_id' => $replacesId,
                    'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                    'created_by_user_id' => $actor->id,
                ]);

                $after = $payment->auditSnapshot();
                if ($possibleDuplicate) {
                    $after['duplicate_warning_acknowledged'] = true;
                }
                if ($receipt !== null) {
                    app(PaymentReceiptService::class)->markLinked($receipt, $payment, $actor);
                    $after['receipt_id'] = $receipt->id;
                }

                StoreAuditEvent::record($store->id, StoreAuditEvent::SUBJECT_PAYMENT, $payment->id, StoreAuditEvent::PAYMENT_RECORDED,
                    null, $after, null, $actor);

                return $payment;
            }));
        } catch (QueryException $e) {
            if ($this->isReferenceUniqueViolation($e)) {
                throw new AdminActionException('Ya existe un pago vigente de este taller con el mismo método y referencia.');
            }

            throw $e;
        }
    }

    public function validatePayment(SubscriptionPayment $payment, User $actor, ?string $note): SubscriptionPayment
    {
        $note = $this->requireText($note, 'La validación exige una nota con la evidencia del pago.');

        return $this->paymentTransition($payment, $actor, StoreAuditEvent::PAYMENT_VALIDATED, null, function (SubscriptionPayment $locked) use ($actor, $note) {
            if (! $locked->isReceived()) {
                throw new AdminActionException('Solo se valida un pago en estado recibido.');
            }
            if ($locked->store->isRejected()) {
                throw new AdminActionException('El registro de este taller fue rechazado: sus pagos no se validan.');
            }

            $locked->forceFill([
                'status' => SubscriptionPayment::STATUS_VALIDATED,
                'validated_at' => now(),
                'validated_by_user_id' => $actor->id,
                'validation_note' => $note,
            ]);
        });
    }

    public function rejectPayment(SubscriptionPayment $payment, User $actor, ?string $reason): SubscriptionPayment
    {
        $reason = $this->requireText($reason, 'Indique el motivo del rechazo del pago.');

        return $this->paymentTransition($payment, $actor, StoreAuditEvent::PAYMENT_REJECTED, $reason, function (SubscriptionPayment $locked) use ($actor, $reason) {
            if (! $locked->isReceived()) {
                throw new AdminActionException('Solo se rechaza un pago recibido. Un pago validado se revierte.');
            }

            $this->markRejected($locked, $actor, $reason);
        });
    }

    /**
     * Revierte un pago validado: pasa a rechazado conservando todos sus datos
     * (validated_* incluidos) y, en la misma transacción, desactiva la
     * suscripción que respalda. El pago no vuelve a quedar disponible.
     */
    public function revertValidation(SubscriptionPayment $payment, User $actor, ?string $reason): SubscriptionPayment
    {
        $reason = $this->requireText($reason, 'Indique el motivo de la reversión.');

        return AuditedWrite::run([AuditedWrite::PAYMENT, AuditedWrite::SUBSCRIPTION], fn () => DB::transaction(function () use ($payment, $actor, $reason) {
            $locked = SubscriptionPayment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isValidated()) {
                throw new AdminActionException('Solo se revierte un pago validado.');
            }

            $before = $locked->auditSnapshot();
            $this->markRejected($locked, $actor, $reason);
            $locked->save();

            StoreAuditEvent::record($locked->store_id, StoreAuditEvent::SUBJECT_PAYMENT, $locked->id, StoreAuditEvent::PAYMENT_VALIDATION_REVERTED,
                $before, $locked->auditSnapshot(), $reason, $actor);

            $subscription = StoreSubscription::where('subscription_payment_id', $locked->id)->lockForUpdate()->first();
            if ($subscription && ! $subscription->isCancelled()) {
                $this->cancel($subscription, $actor, "Reversión del pago #{$locked->id}: {$reason}");
            }

            return $payment->refresh();
        }));
    }

    /**
     * Activa una suscripción con un pago validado y libre del mismo taller.
     * Exige el registro aprobado. Con $enableStore, el taller pasa a active
     * en la misma transacción (el periodo no corre sin que el taller pueda operar).
     */
    public function activate(Store $store, SubscriptionPayment $payment, User $actor, bool $enableStore = false): StoreSubscription
    {
        $wasOperable = WorkshopActivationNotifier::operable($store);

        $subscription = AuditedWrite::run([AuditedWrite::SUBSCRIPTION, AuditedWrite::STORE], fn () => DB::transaction(function () use ($store, $payment, $actor, $enableStore) {
            $lockedStore = Store::whereKey($store->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedStore->isRejected()) {
                throw new AdminActionException('El registro de este taller fue rechazado.');
            }
            if (! $lockedStore->isApproved()) {
                throw new AdminActionException('Primero apruebe el registro del taller: la suscripción no se consume mientras espera aprobación.');
            }

            $lockedPayment = SubscriptionPayment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            $this->assertPaymentAvailable($lockedPayment, $lockedStore);

            // Serializa las activaciones del taller y fija el inicio contiguo.
            StoreSubscription::where('store_id', $lockedStore->id)->lockForUpdate()->get();

            $start = $this->nextStart($lockedStore);
            $end = self::periodEnd($start, $lockedPayment->duration_value, $lockedPayment->duration_unit);
            $this->assertNoOverlap($lockedStore->id, $start, $end);

            $subscription = new StoreSubscription([
                'store_id' => $lockedStore->id,
                'starts_at' => self::forStorage($start),
                'ends_at' => self::forStorage($end),
                'status' => StoreSubscription::STATUS_ACTIVE,
                'created_by_user_id' => $actor->id,
            ]);
            $subscription->subscription_payment_id = $lockedPayment->id;
            $subscription->save();

            StoreAuditEvent::record($lockedStore->id, StoreAuditEvent::SUBJECT_SUBSCRIPTION, $subscription->id, StoreAuditEvent::SUBSCRIPTION_ACTIVATED,
                null, [...$subscription->auditSnapshot(), 'plan_code' => $lockedPayment->plan_code, 'duration_value' => $lockedPayment->duration_value, 'duration_unit' => $lockedPayment->duration_unit], null, $actor);

            if ($enableStore && $lockedStore->status !== Store::STATUS_ACTIVE) {
                $this->stores->enable($lockedStore, $actor, "Activación de la suscripción #{$subscription->id}");
            }

            return $subscription;
        }));

        $store->refresh();

        // Taller que pasa a operar con esta suscripción (p. ej. ya estaba
        // activo con la anterior vencida): aviso tras el commit, sin duplicar
        // el de enable() si también se habilitó (mismo disparador).
        WorkshopActivationNotifier::afterCommit($wasOperable, $store);

        return $subscription;
    }

    /** Desactiva (cancela) una suscripción activa. No cambia el estado del taller. Definitivo. */
    public function deactivate(StoreSubscription $subscription, User $actor, ?string $reason): StoreSubscription
    {
        $reason = $this->requireText($reason, 'Indique el motivo de la desactivación.');

        return AuditedWrite::run(AuditedWrite::SUBSCRIPTION, fn () => DB::transaction(function () use ($subscription, $actor, $reason) {
            $locked = StoreSubscription::whereKey($subscription->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                throw new AdminActionException('La suscripción ya está cancelada.');
            }

            $this->cancel($locked, $actor, $reason);

            return $subscription->refresh();
        }));
    }

    /**
     * Excepción administrativa: cambia el vencimiento de una suscripción
     * activa. El inicio nunca cambia; no puede solapar otra suscripción.
     */
    public function changeExpiry(StoreSubscription $subscription, CarbonInterface $newEndsAt, User $actor, ?string $reason): StoreSubscription
    {
        $reason = $this->requireText($reason, 'Indique el motivo de la excepción.');
        $newEndsAt = CarbonImmutable::instance($newEndsAt)->utc();

        return AuditedWrite::run(AuditedWrite::SUBSCRIPTION, fn () => DB::transaction(function () use ($subscription, $newEndsAt, $actor, $reason) {
            Store::whereKey($subscription->store_id)->lockForUpdate()->first();
            $locked = StoreSubscription::whereKey($subscription->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->isCancelled()) {
                throw new AdminActionException('Una suscripción cancelada no se modifica.');
            }
            if ($newEndsAt->lessThanOrEqualTo($locked->starts_at) || $newEndsAt->lessThanOrEqualTo(now())) {
                throw new AdminActionException('El nuevo vencimiento debe ser posterior al inicio y a la fecha actual. Para terminarla ya, desactívela.');
            }
            if ($newEndsAt->equalTo($locked->ends_at)) {
                throw new AdminActionException('El vencimiento no cambia.');
            }

            $this->assertNoOverlap($locked->store_id, CarbonImmutable::instance($locked->starts_at), $newEndsAt, $locked->id);

            $before = $locked->auditSnapshot();
            $locked->forceFill([
                'ends_at' => self::forStorage($newEndsAt),
                'period_override' => true,
                'override_reason' => $reason,
            ])->save();

            StoreAuditEvent::record($locked->store_id, StoreAuditEvent::SUBJECT_SUBSCRIPTION, $locked->id, StoreAuditEvent::SUBSCRIPTION_EXPIRY_CHANGED,
                $before, $locked->auditSnapshot(), $reason, $actor);

            return $subscription->refresh();
        }));
    }

    /**
     * Regularización: vincula una suscripción histórica (sin pago) a un pago
     * real validado. Si la duración pagada no coincide con el periodo
     * existente, es una excepción y exige motivo.
     */
    public function linkLegacy(StoreSubscription $subscription, SubscriptionPayment $payment, User $actor, ?string $reason = null): StoreSubscription
    {
        return AuditedWrite::run(AuditedWrite::SUBSCRIPTION, fn () => DB::transaction(function () use ($subscription, $payment, $actor, $reason) {
            $locked = StoreSubscription::whereKey($subscription->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->subscription_payment_id !== null) {
                throw new AdminActionException('La suscripción ya está respaldada por un pago.');
            }
            if ($locked->isCancelled()) {
                throw new AdminActionException('Una suscripción cancelada no se regulariza.');
            }

            $lockedPayment = SubscriptionPayment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            $this->assertPaymentAvailable($lockedPayment, $locked->store);

            $expectedEnd = self::periodEnd($locked->starts_at, $lockedPayment->duration_value, $lockedPayment->duration_unit);
            $override = ! $expectedEnd->equalTo($locked->ends_at);
            $reason = trim((string) $reason) ?: null;

            if ($override && $reason === null) {
                throw new AdminActionException('La duración pagada no coincide con el periodo existente: indique el motivo de la excepción.');
            }

            $before = $locked->auditSnapshot();
            $locked->subscription_payment_id = $lockedPayment->id;
            if ($override) {
                $locked->period_override = true;
                $locked->override_reason = $reason;
            }
            $locked->save();

            StoreAuditEvent::record($locked->store_id, StoreAuditEvent::SUBJECT_SUBSCRIPTION, $locked->id, StoreAuditEvent::LEGACY_SUBSCRIPTION_LINKED,
                $before, $locked->auditSnapshot(), $reason, $actor);

            if ($override) {
                StoreAuditEvent::record($locked->store_id, StoreAuditEvent::SUBJECT_SUBSCRIPTION, $locked->id, StoreAuditEvent::SUBSCRIPTION_PERIOD_OVERRIDE,
                    ['expected_ends_at' => $expectedEnd->toIso8601String()], ['ends_at' => $locked->ends_at->toIso8601String()], $reason, $actor);
            }

            return $subscription->refresh();
        }));
    }

    /** Pagos validados del taller que todavía no respaldan ninguna suscripción. */
    public function availablePayments(Store $store)
    {
        return SubscriptionPayment::where('store_id', $store->id)
            ->where('status', SubscriptionPayment::STATUS_VALIDATED)
            ->whereDoesntHave('subscription')
            ->orderBy('received_at')
            ->get();
    }

    protected function referenceTaken(int $storeId, string $method, string $reference): bool
    {
        return SubscriptionPayment::where('store_id', $storeId)
            ->where('method', $method)
            ->where('reference', $reference)
            ->where('status', '!=', SubscriptionPayment::STATUS_REJECTED)
            ->exists();
    }

    /** Solo la violación del índice de referencias; cualquier otro error de BD se relanza. */
    private function isReferenceUniqueViolation(QueryException $e): bool
    {
        $code = $e->errorInfo[1] ?? null;
        $message = $e->getMessage();

        return ($code === 1062 && str_contains($message, 'subscription_payments_reference_unique'))
            // SQLite (tests): SQLITE_CONSTRAINT con las columnas del índice.
            || ($code === 19 && str_contains($message, 'subscription_payments.reference_active'));
    }

    private function paymentTransition(SubscriptionPayment $payment, User $actor, string $action, ?string $reason, callable $apply): SubscriptionPayment
    {
        return AuditedWrite::run(AuditedWrite::PAYMENT, fn () => DB::transaction(function () use ($payment, $actor, $action, $reason, $apply) {
            $locked = SubscriptionPayment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            $before = $locked->auditSnapshot();

            $apply($locked);
            $locked->save();

            StoreAuditEvent::record($locked->store_id, StoreAuditEvent::SUBJECT_PAYMENT, $locked->id, $action,
                $before, $locked->auditSnapshot(), $reason ?? $locked->validation_note, $actor);

            return $payment->refresh();
        }));
    }

    private function markRejected(SubscriptionPayment $payment, User $actor, string $reason): void
    {
        $payment->forceFill([
            'status' => SubscriptionPayment::STATUS_REJECTED,
            'rejected_at' => now(),
            'rejected_by_user_id' => $actor->id,
            'rejection_reason' => $reason,
        ]);
    }

    private function cancel(StoreSubscription $subscription, User $actor, string $reason): void
    {
        $before = $subscription->auditSnapshot();

        $subscription->forceFill([
            'status' => StoreSubscription::STATUS_CANCELLED,
            'deactivated_at' => self::forStorage(now()),
            'deactivated_by_user_id' => $actor->id,
            'deactivation_reason' => $reason,
        ])->save();

        StoreAuditEvent::record($subscription->store_id, StoreAuditEvent::SUBJECT_SUBSCRIPTION, $subscription->id, StoreAuditEvent::SUBSCRIPTION_DEACTIVATED,
            $before, $subscription->auditSnapshot(), $reason, $actor);
    }

    private function assertPaymentAvailable(SubscriptionPayment $payment, Store $store): void
    {
        if ($payment->store_id !== $store->id) {
            throw new AdminActionException('El pago pertenece a otro taller.');
        }
        if (! $payment->isValidated()) {
            throw new AdminActionException('Solo un pago validado respalda una suscripción.');
        }
        if (StoreSubscription::where('subscription_payment_id', $payment->id)->exists()) {
            throw new AdminActionException('Este pago ya respalda otra suscripción.');
        }
    }

    private function assertNoOverlap(int $storeId, CarbonInterface $start, CarbonInterface $end, ?int $ignoreId = null): void
    {
        $overlaps = StoreSubscription::where('store_id', $storeId)
            ->where('status', StoreSubscription::STATUS_ACTIVE)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->exists();

        if ($overlaps) {
            throw new AdminActionException('El periodo se solaparía con otra suscripción activa del taller.');
        }
    }

    private function requireText(?string $text, string $message): string
    {
        $text = trim((string) $text);

        if ($text === '') {
            throw new AdminActionException($message);
        }

        return $text;
    }
}
