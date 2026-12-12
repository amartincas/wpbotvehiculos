<?php

use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\StoreSubscription;
use App\Models\SubscriptionPayment;
use App\Services\Admin\AdminActionException;
use App\Services\Admin\AuditedWrite;
use App\Services\Admin\ProtectedWriteException;
use App\Services\Admin\StoreAdminService;
use App\Services\Billing\DuplicatePaymentWarning;
use App\Services\Billing\SubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    $this->admin = billingAdmin();
    $this->service = app(SubscriptionService::class);
    enforcePaymentRule();
});

describe('registro de pagos', function () {
    it('copia el plan en el pago; cambiar la configuración después no lo altera', function () {
        $store = billingStore();
        $payment = recordPayment($store, $this->admin, ['amount' => '150000.50', 'currency' => 'cop']);

        config(['subscriptions.plans.plan_30d.duration_value' => 45]);

        $payment->refresh();
        expect($payment->status)->toBe(SubscriptionPayment::STATUS_RECEIVED)
            ->and($payment->plan_code)->toBe('plan_30d')
            ->and($payment->duration_value)->toBe(30)
            ->and($payment->duration_unit)->toBe('day')
            ->and((string) $payment->amount)->toBe('150000.50')
            ->and($payment->currency)->toBe('COP')
            ->and($payment->created_by_user_id)->toBe($this->admin->id)
            ->and(StoreAuditEvent::sole()->action)->toBe(StoreAuditEvent::PAYMENT_RECORDED);
    });

    it('rechaza planes deshabilitados, montos inválidos y fechas futuras', function () {
        $store = billingStore();
        config(['subscriptions.plans.plan_3m' => ['label' => '3 meses', 'duration_value' => 3, 'duration_unit' => 'month', 'enabled' => false]]);

        expect(fn () => recordPayment($store, $this->admin, ['plan_code' => 'plan_3m']))->toThrow(AdminActionException::class)
            ->and(fn () => recordPayment($store, $this->admin, ['amount' => '0']))->toThrow(AdminActionException::class)
            ->and(fn () => recordPayment($store, $this->admin, ['amount' => '-5']))->toThrow(AdminActionException::class)
            ->and(fn () => recordPayment($store, $this->admin, ['received_at' => now('America/Bogota')->addDay()->toDateString()]))->toThrow(AdminActionException::class);

        expect(SubscriptionPayment::count())->toBe(0);
    });

    it('rechaza referencias que parecen números de tarjeta', function () {
        expect(fn () => recordPayment(billingStore(), $this->admin, ['reference' => '4111 1111 1111 1111']))
            ->toThrow(AdminActionException::class, 'tarjeta');
    });

    it('normaliza la referencia y bloquea duplicados del mismo taller y método', function () {
        $store = billingStore();
        $first = recordPayment($store, $this->admin, ['reference' => '  ab   123 ']);

        expect($first->reference)->toBe('AB 123')
            ->and(fn () => recordPayment($store, $this->admin, ['reference' => 'AB 123']))->toThrow(AdminActionException::class);

        // Otro método u otro taller: permitido.
        recordPayment($store, $this->admin, ['reference' => 'AB 123', 'method' => 'consignacion']);
        recordPayment(billingStore(), $this->admin, ['reference' => 'AB 123']);

        expect(SubscriptionPayment::count())->toBe(3);
    });

    it('un pago rechazado libera su referencia para el pago corregido', function () {
        $store = billingStore();
        $wrong = recordPayment($store, $this->admin, ['reference' => 'REF-1', 'amount' => '15000']);
        $this->service->rejectPayment($wrong, $this->admin, 'Monto mal digitado');

        $fixed = recordPayment($store, $this->admin, ['reference' => 'REF-1', 'amount' => '150000', 'replaces_payment_id' => $wrong->id]);

        expect($fixed->replaces_payment_id)->toBe($wrong->id)
            ->and($wrong->fresh()->amount)->toEqual('15000.00');
    });

    it('referencia obligatoria para transferencia y consignación; vacía se guarda como NULL', function () {
        $store = billingStore();

        expect(fn () => recordPayment($store, $this->admin, ['reference' => '   ']))->toThrow(AdminActionException::class);

        $cash = recordPayment($store, $this->admin, ['method' => 'efectivo', 'reference' => '  ']);
        expect($cash->reference)->toBeNull();
    });

    it('sin referencia, un posible duplicado exige confirmación explícita que queda auditada', function () {
        $store = billingStore();
        recordPayment($store, $this->admin, ['method' => 'efectivo', 'reference' => null]);

        expect(fn () => recordPayment($store, $this->admin, ['method' => 'efectivo', 'reference' => null]))
            ->toThrow(DuplicatePaymentWarning::class);

        $second = recordPayment($store, $this->admin, ['method' => 'efectivo', 'reference' => null], confirmDuplicate: true);

        expect(StoreAuditEvent::where('subject_id', $second->id)->sole()->after['duplicate_warning_acknowledged'])->toBeTrue();
    });

    it('la base de datos impide dos pagos vigentes con la misma referencia aunque falle la comprobación previa', function () {
        $store = billingStore();
        recordPayment($store, $this->admin, ['reference' => 'DUP-1']);

        $unchecked = new class(app(StoreAdminService::class)) extends SubscriptionService
        {
            protected function referenceTaken(int $storeId, string $method, string $reference): bool
            {
                return false;
            }
        };

        expect(fn () => $unchecked->recordPayment($store, [
            'plan_code' => 'plan_30d', 'amount' => '150000', 'method' => 'transferencia',
            'reference' => 'DUP-1', 'received_at' => now('America/Bogota')->toDateString(),
        ], $this->admin))->toThrow(AdminActionException::class, 'mismo método y referencia');

        expect(SubscriptionPayment::count())->toBe(1);
    });

    it('solo la violación del índice de referencias se convierte en error de negocio', function () {
        $method = new ReflectionMethod(SubscriptionService::class, 'isReferenceUniqueViolation');
        $make = function (int $code, string $message) {
            $pdo = new PDOException($message);
            $pdo->errorInfo = ['23000', $code, $message];

            return new QueryException('mysql', 'insert ...', [], $pdo);
        };

        expect($method->invoke($this->service, $make(1062, "Duplicate entry for key 'subscription_payments_reference_unique'")))->toBeTrue()
            ->and($method->invoke($this->service, $make(1062, "Duplicate entry for key 'stores_registration_reference_unique'")))->toBeFalse()
            ->and($method->invoke($this->service, $make(1452, 'Cannot add or update a child row')))->toBeFalse();
    });
});

describe('inmutabilidad de pagos', function () {
    it('un pago no se crea, modifica ni borra fuera del servicio', function () {
        $store = billingStore();
        $payment = validatedPayment($store, $this->admin);

        expect(fn () => SubscriptionPayment::create(['store_id' => $store->id, 'plan_code' => 'plan_30d', 'duration_value' => 30, 'duration_unit' => 'day', 'amount' => 1, 'method' => 'efectivo', 'received_at' => now()]))
            ->toThrow(ProtectedWriteException::class)
            ->and(fn () => $payment->update(['amount' => '1']))->toThrow(ProtectedWriteException::class)
            ->and(fn () => $payment->delete())->toThrow(ProtectedWriteException::class);
    });

    it('la guarda exige transiciones completas, incluso dentro de AuditedWrite', function () {
        $store = billingStore();
        $received = recordPayment($store, $this->admin);
        $validated = validatedPayment($store, $this->admin);

        $attempt = fn (SubscriptionPayment $p, array $changes) => fn () => AuditedWrite::run(AuditedWrite::PAYMENT, fn () => $p->fresh()->forceFill($changes)->save());

        // Validar y cambiar el monto a la vez.
        expect($attempt($received, ['status' => 'validated', 'validated_at' => now(), 'validated_by_user_id' => $this->admin->id, 'validation_note' => 'ok', 'amount' => '1']))
            ->toThrow(ProtectedWriteException::class)
            // Validar sin nota.
            ->and($attempt($received, ['status' => 'validated', 'validated_at' => now(), 'validated_by_user_id' => $this->admin->id]))
            ->toThrow(ProtectedWriteException::class)
            // Rechazar y cambiar la referencia a la vez.
            ->and($attempt($validated, ['status' => 'rejected', 'rejected_at' => now(), 'rejected_by_user_id' => $this->admin->id, 'rejection_reason' => 'x', 'reference' => 'OTRA']))
            ->toThrow(ProtectedWriteException::class)
            // Guardar un pago validado sin cambiar de estado.
            ->and($attempt($validated, ['notes' => 'nota nueva']))->toThrow(ProtectedWriteException::class)
            // Volver a recibido.
            ->and($attempt($validated, ['status' => 'received']))->toThrow(ProtectedWriteException::class)
            // Borrar los datos de validación al revertir.
            ->and($attempt($validated, ['status' => 'rejected', 'rejected_at' => now(), 'rejected_by_user_id' => $this->admin->id, 'rejection_reason' => 'x', 'validated_at' => null]))
            ->toThrow(ProtectedWriteException::class);

        $rejected = recordPayment($store, $this->admin);
        $this->service->rejectPayment($rejected, $this->admin, 'Ilegible');
        expect($attempt($rejected, ['status' => 'validated', 'validated_at' => now(), 'validated_by_user_id' => $this->admin->id, 'validation_note' => 'ok']))
            ->toThrow(ProtectedWriteException::class);
    });

    it('validar exige nota; rechazar exige motivo; un validado no se rechaza, se revierte', function () {
        $store = billingStore();
        $payment = recordPayment($store, $this->admin);

        expect(fn () => $this->service->validatePayment($payment, $this->admin, ''))->toThrow(AdminActionException::class)
            ->and(fn () => $this->service->rejectPayment($payment, $this->admin, ''))->toThrow(AdminActionException::class);

        $this->service->validatePayment($payment, $this->admin, 'Extracto revisado');

        expect($payment->status)->toBe(SubscriptionPayment::STATUS_VALIDATED)
            ->and($payment->validated_by_user_id)->toBe($this->admin->id)
            ->and(fn () => $this->service->rejectPayment($payment, $this->admin, 'x'))->toThrow(AdminActionException::class)
            ->and(StoreAuditEvent::where('action', StoreAuditEvent::PAYMENT_VALIDATED)->sole()->reason)->toBe('Extracto revisado');
    });

    it('se pueden registrar y validar pagos con el taller pendiente sin consumir suscripción', function () {
        $store = billingStore(Store::STATUS_PENDING, null);
        $payment = validatedPayment($store, $this->admin);

        expect($payment->isValidated())->toBeTrue()
            ->and(StoreSubscription::count())->toBe(0)
            ->and(fn () => $this->service->activate($store, $payment, $this->admin))->toThrow(AdminActionException::class, 'apruebe');

        expect($this->service->availablePayments($store)->pluck('id')->all())->toBe([$payment->id]);
    });
});

describe('activación y periodos', function () {
    it('activa con el taller aprobado y lo habilita en la misma operación', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $payment = validatedPayment($store, $this->admin);

        $subscription = $this->service->activate($store, $payment, $this->admin, enableStore: true);

        expect($subscription->subscription_payment_id)->toBe($payment->id)
            ->and($subscription->created_by_user_id)->toBe($this->admin->id)
            ->and($store->status)->toBe(Store::STATUS_ACTIVE)
            ->and($store->canOperateWorkshop())->toBeTrue()
            ->and(StoreAuditEvent::whereIn('action', [StoreAuditEvent::SUBSCRIPTION_ACTIVATED, StoreAuditEvent::STORE_STATUS_CHANGED])->count())->toBe(2);
    });

    it('si falla la habilitación, no queda suscripción', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $payment = validatedPayment($store, $this->admin);

        $this->mock(StoreAdminService::class, fn ($mock) => $mock->shouldReceive('enable')->andThrow(new AdminActionException('falla simulada')));

        expect(fn () => app(SubscriptionService::class)->activate($store, $payment, $this->admin, enableStore: true))
            ->toThrow(AdminActionException::class, 'falla simulada');

        expect(StoreSubscription::count())->toBe(0)
            ->and(StoreAuditEvent::where('action', StoreAuditEvent::SUBSCRIPTION_ACTIVATED)->count())->toBe(0)
            ->and($store->fresh()->status)->toBe(Store::STATUS_PENDING);
    });

    it('30 días calendario desde las 00:00 de Bogotá, guardado en UTC, con vencimiento exclusivo', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 23:30', 'America/Bogota')->utc());
        $store = billingStore(Store::STATUS_PENDING);

        $subscription = $this->service->activate($store, validatedPayment($store, $this->admin), $this->admin, enableStore: true);

        expect($subscription->starts_at->utc()->toDateTimeString())->toBe('2026-12-15 05:00:00')
            ->and($subscription->ends_at->utc()->toDateTimeString())->toBe('2027-01-14 05:00:00')
            ->and($store->canOperateWorkshop(CarbonImmutable::parse('2027-01-14 04:59:59', 'UTC')))->toBeTrue()
            ->and($store->canOperateWorkshop(CarbonImmutable::parse('2027-01-14 05:00:00', 'UTC')))->toBeFalse();
    });

    it('los planes por meses usan meses calendario sin desbordar', function () {
        config(['subscriptions.plans.plan_1m' => ['label' => '1 mes', 'duration_value' => 1, 'duration_unit' => 'month', 'enabled' => true]]);
        $this->travelTo(CarbonImmutable::parse('2027-01-31 10:00', 'America/Bogota')->utc());
        $store = billingStore(Store::STATUS_PENDING);

        $subscription = $this->service->activate($store, validatedPayment($store, $this->admin, ['plan_code' => 'plan_1m']), $this->admin);

        expect($subscription->ends_at->setTimezone('America/Bogota')->toDateTimeString())->toBe('2027-02-28 00:00:00');
    });

    it('la duración concedida es la copiada en el pago, no la configuración actual', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $payment = validatedPayment($store, $this->admin);
        config(['subscriptions.plans.plan_30d.duration_value' => 45]);

        $subscription = $this->service->activate($store, $payment, $this->admin);

        expect((int) $subscription->starts_at->diffInDays($subscription->ends_at))->toBe(30);
    });

    it('la renovación anticipada es contigua y no se solapa', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $first = $this->service->activate($store, validatedPayment($store, $this->admin), $this->admin, enableStore: true);

        $this->travel(10)->days();
        $second = $this->service->activate($store, validatedPayment($store, $this->admin), $this->admin);

        expect($second->starts_at->equalTo($first->ends_at))->toBeTrue()
            ->and($store->fresh()->canOperateWorkshop())->toBeTrue();

        $this->travelTo($first->ends_at->copy()->addMinute());
        expect($store->fresh()->canOperateWorkshop())->toBeTrue();
    });

    it('nunca empieza en el pasado: tras un hueco, el periodo arranca hoy', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'America/Bogota')->utc());
        $store = billingStore(Store::STATUS_PENDING);
        $payment = validatedPayment($store, $this->admin, ['received_at' => '2026-11-20']);

        $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00', 'America/Bogota')->utc());
        $subscription = $this->service->activate($store, $payment, $this->admin);

        expect($subscription->starts_at->setTimezone('America/Bogota')->toDateTimeString())->toBe('2026-12-10 00:00:00');
    });

    it('un pago respalda una sola suscripción (servicio y base de datos)', function () {
        $store = billingStore(Store::STATUS_ACTIVE);
        $payment = validatedPayment($store, $this->admin);
        $this->service->activate($store, $payment, $this->admin);

        expect(fn () => $this->service->activate($store, $payment, $this->admin))->toThrow(AdminActionException::class, 'ya respalda');

        expect(fn () => AuditedWrite::run(AuditedWrite::SUBSCRIPTION, function () use ($store, $payment) {
            $copy = new StoreSubscription(['store_id' => $store->id, 'starts_at' => now()->addYear(), 'ends_at' => now()->addYear()->addMonth()]);
            $copy->subscription_payment_id = $payment->id;
            $copy->save();
        }))->toThrow(QueryException::class);
    });

    it('un pago recibido, rechazado o de otro taller no activa', function () {
        $store = billingStore(Store::STATUS_ACTIVE);
        $received = recordPayment($store, $this->admin);
        $foreign = validatedPayment(billingStore(), $this->admin);

        expect(fn () => $this->service->activate($store, $received, $this->admin))->toThrow(AdminActionException::class)
            ->and(fn () => $this->service->activate($store, $foreign, $this->admin))->toThrow(AdminActionException::class);
    });
});

describe('reversión, cancelación y excepciones', function () {
    it('revertir conserva todos los datos del pago y desactiva la suscripción en la misma operación', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $payment = validatedPayment($store, $this->admin);
        $subscription = $this->service->activate($store, $payment, $this->admin, enableStore: true);
        $original = $payment->fresh()->only(['amount', 'currency', 'method', 'reference', 'received_at', 'plan_code', 'duration_value', 'validated_at', 'validated_by_user_id', 'validation_note']);

        $this->service->revertValidation($payment, $this->admin, 'Consignación devuelta por el banco');

        $payment->refresh();
        expect($payment->status)->toBe(SubscriptionPayment::STATUS_REJECTED)
            ->and($payment->only(array_keys($original)))->toEqual($original)
            ->and($payment->rejection_reason)->toBe('Consignación devuelta por el banco')
            ->and($subscription->fresh()->status)->toBe(StoreSubscription::STATUS_CANCELLED)
            ->and($subscription->fresh()->subscription_payment_id)->toBe($payment->id)
            ->and($store->fresh()->status)->toBe(Store::STATUS_ACTIVE)
            ->and($store->fresh()->canOperateWorkshop())->toBeFalse()
            ->and(StoreAuditEvent::where('action', StoreAuditEvent::PAYMENT_VALIDATION_REVERTED)->count())->toBe(1)
            ->and(StoreAuditEvent::where('action', StoreAuditEvent::SUBSCRIPTION_DEACTIVATED)->count())->toBe(1);

        expect(fn () => $this->service->activate($store, $payment, $this->admin))->toThrow(AdminActionException::class);
    });

    it('si la desactivación de la suscripción falla, la reversión no se aplica', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $payment = validatedPayment($store, $this->admin);
        $this->service->activate($store, $payment, $this->admin, enableStore: true);

        StoreSubscription::updating(fn () => throw new RuntimeException('fallo simulado'));

        expect(fn () => $this->service->revertValidation($payment, $this->admin, 'x'))->toThrow(RuntimeException::class);

        expect($payment->fresh()->status)->toBe(SubscriptionPayment::STATUS_VALIDATED)
            ->and(StoreAuditEvent::where('action', StoreAuditEvent::PAYMENT_VALIDATION_REVERTED)->count())->toBe(0);
    });

    it('desactivar una suscripción exige motivo, no cambia el estado del taller y es definitivo', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $subscription = $this->service->activate($store, validatedPayment($store, $this->admin), $this->admin, enableStore: true);

        expect(fn () => $this->service->deactivate($subscription, $this->admin, ''))->toThrow(AdminActionException::class);

        $this->service->deactivate($subscription, $this->admin, 'Solicitud del cliente');

        expect($subscription->status)->toBe(StoreSubscription::STATUS_CANCELLED)
            ->and($subscription->deactivated_by_user_id)->toBe($this->admin->id)
            ->and($store->fresh()->status)->toBe(Store::STATUS_ACTIVE)
            ->and(fn () => $this->service->deactivate($subscription, $this->admin, 'otra vez'))->toThrow(AdminActionException::class)
            ->and(fn () => AuditedWrite::run(AuditedWrite::SUBSCRIPTION, fn () => $subscription->forceFill(['status' => 'active'])->save()))
            ->toThrow(ProtectedWriteException::class);
    });

    it('ajustar el vencimiento es una excepción auditada que no mueve el inicio ni solapa', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $first = $this->service->activate($store, validatedPayment($store, $this->admin), $this->admin, enableStore: true);
        $second = $this->service->activate($store, validatedPayment($store, $this->admin), $this->admin);
        $originalStart = $first->starts_at->copy();

        expect(fn () => $this->service->changeExpiry($first, $first->ends_at->copy()->addDays(5), $this->admin, ''))->toThrow(AdminActionException::class)
            ->and(fn () => $this->service->changeExpiry($first, $first->ends_at->copy()->addDays(5), $this->admin, 'Compensación'))->toThrow(AdminActionException::class, 'solaparía')
            ->and(fn () => $this->service->changeExpiry($first, now()->subDay(), $this->admin, 'x'))->toThrow(AdminActionException::class);

        $this->service->changeExpiry($second, $second->ends_at->copy()->addDays(5), $this->admin, 'Compensación por caída del servicio');

        $second->refresh();
        expect($second->period_override)->toBeTrue()
            ->and($second->override_reason)->toBe('Compensación por caída del servicio')
            ->and($first->fresh()->starts_at->equalTo($originalStart))->toBeTrue()
            ->and(StoreAuditEvent::where('action', StoreAuditEvent::SUBSCRIPTION_EXPIRY_CHANGED)->sole()->reason)->toBe('Compensación por caída del servicio');
    });

    it('el periodo no se edita ni se borra fuera del servicio', function () {
        $store = billingStore(Store::STATUS_ACTIVE);
        $subscription = $this->service->activate($store, validatedPayment($store, $this->admin), $this->admin);

        expect(fn () => $subscription->update(['ends_at' => now()->addYear()]))->toThrow(ProtectedWriteException::class)
            ->and(fn () => $subscription->delete())->toThrow(ProtectedWriteException::class);

        $subscription->fresh()->update(['notes' => 'Nota libre']);
        expect($subscription->fresh()->notes)->toBe('Nota libre');
    });
});

describe('regularización de suscripciones históricas', function () {
    it('vincula un pago con la misma duración sin excepción y pasa a contar con la regla activa', function () {
        $store = billingStore(Store::STATUS_ACTIVE, null);
        $start = CarbonImmutable::now('America/Bogota')->startOfDay()->subDays(5)->utc();
        $legacy = StoreSubscription::create(['store_id' => $store->id, 'starts_at' => $start, 'ends_at' => SubscriptionService::periodEnd($start, 30, 'day')]);

        expect($store->canOperateWorkshop())->toBeFalse();

        $this->service->linkLegacy($legacy, validatedPayment($store, $this->admin), $this->admin);

        expect($legacy->fresh()->period_override)->toBeFalse()
            ->and($store->fresh()->canOperateWorkshop())->toBeTrue()
            ->and(StoreAuditEvent::where('action', StoreAuditEvent::LEGACY_SUBSCRIPTION_LINKED)->count())->toBe(1)
            ->and(StoreAuditEvent::where('action', StoreAuditEvent::SUBSCRIPTION_PERIOD_OVERRIDE)->count())->toBe(0);
    });

    it('si la duración no coincide exige motivo y queda como excepción', function () {
        $store = billingStore(Store::STATUS_ACTIVE, null);
        $legacy = StoreSubscription::create(['store_id' => $store->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonths(2)]);
        $payment = validatedPayment($store, $this->admin);

        expect(fn () => $this->service->linkLegacy($legacy, $payment, $this->admin))->toThrow(AdminActionException::class);

        $this->service->linkLegacy($legacy, $payment, $this->admin, 'Acuerdo comercial previo: 2 meses por un pago');

        expect($legacy->fresh()->period_override)->toBeTrue()
            ->and(StoreAuditEvent::where('action', StoreAuditEvent::SUBSCRIPTION_PERIOD_OVERRIDE)->count())->toBe(1);
    });
});
