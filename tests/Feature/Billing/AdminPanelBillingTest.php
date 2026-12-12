<?php

use App\Filament\Resources\Stores\Pages\CreateStore;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Stores\Pages\ViewStore;
use App\Filament\Resources\Stores\RelationManagers\AuditEventsRelationManager;
use App\Filament\Resources\Stores\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\Stores\RelationManagers\SubscriptionsRelationManager;
use App\Filament\Resources\Stores\StoreResource;
use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\StoreSubscription;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Billing\SubscriptionService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->admin = billingAdmin();
    $this->actingAs($this->admin);
    enforcePaymentRule();
});

function relationManager(string $class, Store $store)
{
    return Livewire::test($class, ['ownerRecord' => $store, 'pageClass' => EditStore::class]);
}

describe('acciones del taller', function () {
    it('aprobar desde el panel acepta el registro sin habilitar el taller', function () {
        $store = billingStore(Store::STATUS_PENDING, null);

        Livewire::test(ViewStore::class, ['record' => $store->getRouteKey()])
            ->assertActionHidden('grantDemo')
            ->assertActionHidden('enableStore')
            ->callAction('approveRegistration', ['reason' => ''])
            ->assertHasNoActionErrors();

        expect($store->fresh()->status)->toBe(Store::STATUS_PENDING)
            ->and($store->fresh()->isApproved())->toBeTrue();
    });

    it('conceder demo exige motivo', function () {
        $store = billingStore(Store::STATUS_PENDING);

        Livewire::test(ViewStore::class, ['record' => $store->getRouteKey()])
            ->callAction('grantDemo', ['reason' => ''])
            ->assertHasActionErrors(['reason' => 'required']);

        expect($store->fresh()->status)->toBe(Store::STATUS_PENDING);

        Livewire::test(ViewStore::class, ['record' => $store->getRouteKey()])
            ->callAction('grantDemo', ['reason' => 'Piloto'])
            ->assertHasNoActionErrors();

        expect($store->fresh()->status)->toBe(Store::STATUS_DEMO);
    });

    it('rechazar desde el panel deja el taller inactivo y oculta las demás acciones', function () {
        $store = billingStore(Store::STATUS_PENDING, null);

        Livewire::test(ViewStore::class, ['record' => $store->getRouteKey()])
            ->callAction('rejectRegistration', ['reason' => 'Solicitud duplicada'])
            ->assertHasNoActionErrors();

        expect($store->fresh()->isRejected())->toBeTrue();

        Livewire::test(ViewStore::class, ['record' => $store->getRouteKey()])
            ->assertActionHidden('approveRegistration')
            ->assertActionHidden('grantDemo')
            ->assertActionHidden('deactivateStore');
    });

    it('el alta desde el panel nace pendiente y aprobada, sin elegir estado', function () {
        Livewire::test(CreateStore::class)
            ->assertFormFieldDoesNotExist('status')
            ->fillForm(['name' => 'Taller del Panel', 'personality_type' => 'asesor', 'system_prompt' => 'Asistente'])
            ->call('create')
            ->assertHasNoFormErrors();

        $store = Store::where('name', 'Taller del Panel')->sole();
        expect($store->status)->toBe(Store::STATUS_PENDING)
            ->and($store->isApproved())->toBeTrue()
            ->and($store->auditEvents()->pluck('action')->all())->toBe([StoreAuditEvent::STORE_REGISTERED, StoreAuditEvent::STORE_APPROVED]);
    });

    it('el formulario de edición no expone el estado', function () {
        $store = billingStore(Store::STATUS_ACTIVE);

        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])
            ->assertFormFieldDoesNotExist('status');
    });

    it('el menú cuenta las solicitudes pendientes de revisión', function () {
        billingStore(Store::STATUS_PENDING, null);
        billingStore(Store::STATUS_PENDING, null);
        billingStore(Store::STATUS_PENDING, Store::REVIEW_APPROVED);

        expect(StoreResource::getNavigationBadge())->toBe('2');
    });

    it('un taller con historial de auditoría no se borra', function () {
        $store = billingStore(Store::STATUS_PENDING, null);
        expect(StoreResource::canDelete($store))->toBeTrue();

        app(\App\Services\Admin\StoreAdminService::class)->approve($store, $this->admin);
        expect(StoreResource::canDelete($store->fresh()))->toBeFalse();
    });
});

describe('pagos y suscripciones desde el panel', function () {
    it('flujo completo: registrar pago, validarlo y activar habilitando el taller', function () {
        $store = billingStore(Store::STATUS_PENDING);

        relationManager(PaymentsRelationManager::class, $store)
            ->callAction(TestAction::make('recordPayment')->table(), [
                'plan_code' => 'plan_30d',
                'amount' => '150000',
                'currency' => 'COP',
                'method' => 'transferencia',
                'reference' => 'TRX-777',
                'received_at' => now('America/Bogota')->toDateString(),
            ])
            ->assertHasNoActionErrors();

        $payment = SubscriptionPayment::sole();

        relationManager(PaymentsRelationManager::class, $store)
            ->callAction(TestAction::make('validatePayment')->table($payment), ['note' => 'Extracto revisado'])
            ->assertHasNoActionErrors();

        expect($payment->fresh()->isValidated())->toBeTrue();

        relationManager(SubscriptionsRelationManager::class, $store)
            ->callAction(TestAction::make('activateSubscription')->table(), ['payment_id' => $payment->id, 'enable_store' => true])
            ->assertHasNoActionErrors();

        expect(StoreSubscription::sole()->subscription_payment_id)->toBe($payment->id)
            ->and($store->fresh()->status)->toBe(Store::STATUS_ACTIVE)
            ->and($store->fresh()->canOperateWorkshop())->toBeTrue();
    });

    it('una regla de negocio incumplida no registra nada (referencia de tarjeta)', function () {
        $store = billingStore(Store::STATUS_PENDING);

        relationManager(PaymentsRelationManager::class, $store)
            ->callAction(TestAction::make('recordPayment')->table(), [
                'plan_code' => 'plan_30d', 'amount' => '150000', 'currency' => 'COP', 'method' => 'transferencia',
                'reference' => '4111111111111111', 'received_at' => now('America/Bogota')->toDateString(),
            ]);

        expect(SubscriptionPayment::count())->toBe(0);
    });

    it('activar no está disponible mientras el registro no esté aprobado', function () {
        $store = billingStore(Store::STATUS_PENDING, null);

        relationManager(SubscriptionsRelationManager::class, $store)
            ->assertActionHidden(TestAction::make('activateSubscription')->table());
    });

    it('el periodo no se crea ni edita a mano', function () {
        $store = billingStore(Store::STATUS_ACTIVE);
        $subscription = app(SubscriptionService::class)->activate($store, validatedPayment($store, $this->admin), $this->admin);

        relationManager(SubscriptionsRelationManager::class, $store)
            ->assertActionDoesNotExist(TestAction::make('create')->table())
            ->assertActionDoesNotExist(TestAction::make('edit')->table($subscription))
            ->assertActionDoesNotExist(TestAction::make('delete')->table($subscription));
    });

    it('revertir un pago validado desde el panel desactiva su suscripción', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $payment = validatedPayment($store, $this->admin);
        $subscription = app(SubscriptionService::class)->activate($store, $payment, $this->admin, enableStore: true);

        relationManager(PaymentsRelationManager::class, $store)
            ->callAction(TestAction::make('revertValidation')->table($payment), ['reason' => 'Rechazado por el banco'])
            ->assertHasNoActionErrors();

        expect($payment->fresh()->isRejected())->toBeTrue()
            ->and($subscription->fresh()->isCancelled())->toBeTrue();
    });

    it('la auditoría se muestra en solo lectura', function () {
        $store = billingStore(Store::STATUS_PENDING, null);
        app(\App\Services\Admin\StoreAdminService::class)->approve($store, $this->admin);

        relationManager(AuditEventsRelationManager::class, $store)
            ->assertCanSeeTableRecords($store->auditEvents)
            ->assertActionDoesNotExist(TestAction::make('create')->table())
            ->assertActionDoesNotExist(TestAction::make('edit')->table($store->auditEvents->first()))
            ->assertActionDoesNotExist(TestAction::make('delete')->table($store->auditEvents->first()));
    });
});

describe('comando STORE por WhatsApp', function () {
    beforeEach(function () {
        config(['services.whatsapp.app_secret' => TEST_META_APP_SECRET, 'services.whatsapp.graph_version' => 'v20.0']);
        \Illuminate\Support\Facades\Queue::fake();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);
        $this->admin->update(['whatsapp' => '573008887766']);
    });

    function storeCommand(string $text): void
    {
        postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [metaTextMessage('573008887766', $text)])))->assertOk();
    }

    it('DEMO sin motivo se rechaza y responde el error', function () {
        $store = billingStore(Store::STATUS_INACTIVE);

        storeCommand("STORE {$store->id} DEMO");

        expect($store->fresh()->status)->toBe(Store::STATUS_INACTIVE);
        Http::assertSent(fn (HttpRequest $request) => $request['to'] === '573008887766'
            && str_contains($request['text']['body'] ?? '', 'motivo'));
    });

    it('DEMO con motivo concede demo y audita al superadmin con origen whatsapp_command', function () {
        $store = billingStore(Store::STATUS_INACTIVE);

        storeCommand("STORE {$store->id} DEMO Piloto acordado por llamada");

        $event = StoreAuditEvent::sole();
        expect($store->fresh()->status)->toBe(Store::STATUS_DEMO)
            ->and($event->action)->toBe(StoreAuditEvent::STORE_DEMO_GRANTED)
            ->and($event->source)->toBe(StoreAuditEvent::SOURCE_WHATSAPP_COMMAND)
            ->and($event->user_id)->toBe($this->admin->id)
            ->and($event->reason)->toBe('Piloto acordado por llamada');
    });

    it('ACTIVE sin suscripción validada no habilita', function () {
        $store = billingStore(Store::STATUS_INACTIVE);

        storeCommand("STORE {$store->id} ACTIVE");

        expect($store->fresh()->status)->toBe(Store::STATUS_INACTIVE)
            ->and(StoreAuditEvent::count())->toBe(0);
    });
});
