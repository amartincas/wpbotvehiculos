<?php

use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\StoreSubscription;
use App\Services\Admin\AdminActionException;
use App\Services\Admin\AuditedWrite;
use App\Services\Admin\ProtectedWriteException;
use App\Services\Admin\StoreAdminService;
use App\Services\Billing\SubscriptionService;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    $this->admin = billingAdmin();
    $this->service = app(StoreAdminService::class);
    $this->subscriptions = app(SubscriptionService::class);
    enforcePaymentRule();
});

describe('aprobación y rechazo', function () {
    it('aprobar sin suscripción acepta el registro pero el taller sigue pendiente y no opera', function () {
        $store = billingStore(Store::STATUS_PENDING, null);

        $this->service->approve($store, $this->admin);

        expect($store->status)->toBe(Store::STATUS_PENDING)
            ->and($store->review_decision)->toBe(Store::REVIEW_APPROVED)
            ->and($store->reviewed_by_user_id)->toBe($this->admin->id)
            ->and($store->canOperateWorkshop())->toBeFalse();

        $event = StoreAuditEvent::sole();
        expect($event->action)->toBe(StoreAuditEvent::STORE_APPROVED)
            ->and($event->before)->toBe(['status' => 'pending', 'review_decision' => null])
            ->and($event->after)->toMatchArray(['status' => 'pending', 'review_decision' => 'approved', 'legacy' => false])
            ->and($event->user_id)->toBe($this->admin->id)
            ->and($event->source)->toBe(StoreAuditEvent::SOURCE_PANEL);
    });

    it('un registro ya revisado no se vuelve a aprobar', function () {
        $store = billingStore(Store::STATUS_PENDING, Store::REVIEW_APPROVED);

        expect(fn () => $this->service->approve($store, $this->admin))->toThrow(AdminActionException::class);
    });

    it('regularizar un taller histórico exige motivo y no cambia su estado', function () {
        $store = billingStore(Store::STATUS_ACTIVE, null);

        expect(fn () => $this->service->approve($store, $this->admin))->toThrow(AdminActionException::class);

        $this->service->approve($store, $this->admin, 'Regularización: taller operando desde 2026');

        expect($store->status)->toBe(Store::STATUS_ACTIVE)
            ->and($store->isApproved())->toBeTrue()
            ->and(StoreAuditEvent::sole()->after['legacy'])->toBeTrue()
            ->and(StoreAuditEvent::sole()->reason)->toBe('Regularización: taller operando desde 2026');
    });

    it('rechazar deja el taller inactivo y rechazado, con motivo obligatorio', function () {
        $store = billingStore(Store::STATUS_PENDING, null);

        expect(fn () => $this->service->reject($store, $this->admin, ' '))->toThrow(AdminActionException::class);

        $this->service->reject($store, $this->admin, 'Datos falsos');

        expect($store->status)->toBe(Store::STATUS_INACTIVE)
            ->and($store->review_decision)->toBe(Store::REVIEW_REJECTED)
            ->and(StoreAuditEvent::sole()->action)->toBe(StoreAuditEvent::STORE_REJECTED);
    });

    it('un taller rechazado es terminal: ninguna transición, pago ni activación', function () {
        $store = billingStore(Store::STATUS_PENDING, null);
        $this->service->reject($store, $this->admin, 'Duplicado');

        expect(fn () => $this->service->approve($store, $this->admin, 'x'))->toThrow(AdminActionException::class)
            ->and(fn () => $this->service->grantDemo($store, $this->admin, 'x'))->toThrow(AdminActionException::class)
            ->and(fn () => $this->service->enable($store, $this->admin))->toThrow(AdminActionException::class)
            ->and(fn () => $this->service->deactivate($store, $this->admin, 'x'))->toThrow(AdminActionException::class)
            ->and(fn () => recordPayment($store, $this->admin))->toThrow(AdminActionException::class);

        expect($store->fresh()->status)->toBe(Store::STATUS_INACTIVE);
    });

    it('una solicitud aprobada no se rechaza; se desactiva', function () {
        $store = billingStore(Store::STATUS_PENDING, Store::REVIEW_APPROVED);

        expect(fn () => $this->service->reject($store, $this->admin, 'x'))->toThrow(AdminActionException::class);

        $this->service->deactivate($store, $this->admin, 'No pagó');
        expect($store->status)->toBe(Store::STATUS_INACTIVE)->and($store->isApproved())->toBeTrue();
    });
});

describe('demo, habilitación y desactivación', function () {
    it('solo grantDemo concede demo: exige aprobación y motivo', function () {
        $unreviewed = billingStore(Store::STATUS_PENDING, null);
        expect(fn () => $this->service->grantDemo($unreviewed, $this->admin, 'Prueba'))->toThrow(AdminActionException::class);

        $store = billingStore(Store::STATUS_PENDING);
        expect(fn () => $this->service->grantDemo($store, $this->admin, ''))->toThrow(AdminActionException::class);

        $this->service->grantDemo($store, $this->admin, 'Piloto de dos semanas');

        expect($store->status)->toBe(Store::STATUS_DEMO)
            ->and($store->canOperateWorkshop())->toBeTrue()
            ->and(StoreAuditEvent::sole()->action)->toBe(StoreAuditEvent::STORE_DEMO_GRANTED)
            ->and(StoreAuditEvent::sole()->reason)->toBe('Piloto de dos semanas');
    });

    it('un taller activo no pasa a demo', function () {
        $store = billingStore(Store::STATUS_ACTIVE);

        expect(fn () => $this->service->grantDemo($store, $this->admin, 'x'))->toThrow(AdminActionException::class);
    });

    it('demo → active exige suscripción vigente con pago validado', function () {
        $store = billingStore(Store::STATUS_DEMO);

        expect(fn () => $this->service->enable($store, $this->admin))->toThrow(AdminActionException::class);

        $this->subscriptions->activate($store, validatedPayment($store, $this->admin), $this->admin);
        $this->service->enable($store, $this->admin);

        expect($store->status)->toBe(Store::STATUS_ACTIVE)
            ->and($store->canOperateWorkshop())->toBeTrue()
            ->and(StoreAuditEvent::where('action', StoreAuditEvent::STORE_STATUS_CHANGED)->sole()->before['status'])->toBe('demo');
    });

    it('una suscripción histórica sin pago no habilita', function () {
        $store = billingStore(Store::STATUS_INACTIVE);
        StoreSubscription::create(['store_id' => $store->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()]);

        expect(fn () => $this->service->enable($store, $this->admin))->toThrow(AdminActionException::class);
    });

    it('una solicitud sin revisar no se desactiva (se rechaza)', function () {
        $store = billingStore(Store::STATUS_PENDING, null);

        expect(fn () => $this->service->deactivate($store, $this->admin, 'x'))->toThrow(AdminActionException::class);
    });

    it('desactivar no toca suscripciones ni encargados', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $subscription = $this->subscriptions->activate($store, validatedPayment($store, $this->admin), $this->admin, enableStore: true);

        $this->service->deactivate($store, $this->admin, 'Mora');

        expect($store->status)->toBe(Store::STATUS_INACTIVE)
            ->and($subscription->fresh()->status)->toBe(StoreSubscription::STATUS_ACTIVE)
            ->and($store->canOperateWorkshop())->toBeFalse();
    });

    it('el alta por el superadmin nace pendiente y aprobada, con sus eventos', function () {
        $store = $this->service->createByAdmin(['name' => 'Taller Nuevo', 'status' => 'active', 'personality_type' => 'asesor'], $this->admin);

        expect($store->status)->toBe(Store::STATUS_PENDING)
            ->and($store->isApproved())->toBeTrue()
            ->and($store->canOperateWorkshop())->toBeFalse()
            ->and(StoreAuditEvent::pluck('action')->all())->toBe([StoreAuditEvent::STORE_REGISTERED, StoreAuditEvent::STORE_APPROVED]);
    });
});

describe('protecciones', function () {
    it('escribir el estado o la revisión fuera del servicio falla', function () {
        $store = billingStore(Store::STATUS_PENDING);

        expect(fn () => $store->update(['status' => 'active']))->toThrow(ProtectedWriteException::class)
            ->and(fn () => $store->forceFill(['review_decision' => 'rejected'])->save())->toThrow(ProtectedWriteException::class)
            ->and($store->fresh()->status)->toBe(Store::STATUS_PENDING);

        // Otros campos siguen editables.
        $store->refresh()->update(['name' => 'Otro nombre']);
        expect($store->fresh()->name)->toBe('Otro nombre');
    });

    it('AuditedWrite libera la autorización aunque la operación falle', function () {
        $store = billingStore(Store::STATUS_PENDING);

        expect(fn () => AuditedWrite::run(AuditedWrite::STORE, fn () => throw new RuntimeException('falla')))->toThrow(RuntimeException::class)
            ->and(AuditedWrite::allows(AuditedWrite::STORE))->toBeFalse()
            ->and(fn () => $store->update(['status' => 'active']))->toThrow(ProtectedWriteException::class);
    });

    it('una transición fallida no deja cambios ni eventos', function () {
        $store = billingStore(Store::STATUS_INACTIVE);

        expect(fn () => $this->service->enable($store, $this->admin))->toThrow(AdminActionException::class);

        expect($store->fresh()->status)->toBe(Store::STATUS_INACTIVE)
            ->and(StoreAuditEvent::count())->toBe(0);
    });

    it('los eventos de auditoría no se modifican ni se borran', function () {
        $store = billingStore(Store::STATUS_PENDING, null);
        $this->service->approve($store, $this->admin);
        $event = StoreAuditEvent::sole();

        expect(fn () => $event->update(['reason' => 'otro']))->toThrow(ProtectedWriteException::class)
            ->and(fn () => $event->delete())->toThrow(ProtectedWriteException::class)
            ->and(StoreAuditEvent::count())->toBe(1);
    });
});

describe('regla de operación', function () {
    it('matriz con la regla de pago activa', function (string $status, string $subscription, bool $expected) {
        $store = billingStore($status);
        $admin = $this->admin;

        match ($subscription) {
            'none' => null,
            'validated' => AuditedWrite::run([AuditedWrite::SUBSCRIPTION, AuditedWrite::PAYMENT], function () use ($store, $admin) {
                $payment = validatedPayment($store, $admin);
                $sub = new StoreSubscription(['store_id' => $store->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(10)]);
                $sub->subscription_payment_id = $payment->id;
                $sub->save();
            }),
            'expired' => AuditedWrite::run(AuditedWrite::SUBSCRIPTION, function () use ($store, $admin) {
                $sub = new StoreSubscription(['store_id' => $store->id, 'starts_at' => now()->subMonth(), 'ends_at' => now()->subDay()]);
                $sub->subscription_payment_id = validatedPayment($store, $admin)->id;
                $sub->save();
            }),
            'legacy' => StoreSubscription::create(['store_id' => $store->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(10)]),
        };

        expect($store->fresh()->canOperateWorkshop())->toBe($expected);
    })->with([
        'pending con pago' => ['pending', 'validated', false],
        'inactive con pago' => ['inactive', 'validated', false],
        'demo sin suscripción' => ['demo', 'none', true],
        'active con pago validado vigente' => ['active', 'validated', true],
        'active vencida' => ['active', 'expired', false],
        'active sin suscripción' => ['active', 'none', false],
        'active con suscripción histórica sin pago' => ['active', 'legacy', false],
    ]);

    it('con el flag apagado se conserva la regla anterior', function () {
        enforcePaymentRule(false);

        $demo = billingStore(Store::STATUS_DEMO);
        expect($demo->canOperateWorkshop())->toBeFalse();

        $legacy = billingStore(Store::STATUS_ACTIVE);
        StoreSubscription::create(['store_id' => $legacy->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(10)]);
        expect($legacy->canOperateWorkshop())->toBeTrue();
    });
});
