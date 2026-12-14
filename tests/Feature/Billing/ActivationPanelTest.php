<?php

use App\Filament\Pages\WhatsAppPlatformSettingsPage;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Stores\Pages\ViewStore;
use App\Filament\Resources\Stores\RelationManagers\PaymentReceiptsRelationManager;
use App\Filament\Resources\Stores\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\Stores\Schemas\StoreActivationStatus;
use App\Models\PaymentReceipt;
use App\Models\PlatformSettingAudit;
use App\Models\Store;
use App\Models\SubscriptionPayment;
use App\Models\WhatsAppPlatformSetting;
use App\Services\Admin\AuditedWrite;
use App\Services\Billing\PaymentReceiptService;
use App\Services\Billing\SubscriptionService;
use App\Services\Platform\PlatformSettings;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    Http::fake();
    Storage::fake('local');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->admin = billingAdmin();
    $this->actingAs($this->admin);
    enforcePaymentRule();
});

function apRelation(string $class, Store $store)
{
    return Livewire::test($class, ['ownerRecord' => $store, 'pageClass' => EditStore::class]);
}

/** Comprobante pendiente del taller (sin pasar por WhatsApp). */
function apReceipt(Store $store): PaymentReceipt
{
    $contact = \App\Models\Contact::firstOrCreate(['phone' => '573001234567']);
    Storage::disk('local')->put('payment_receipts/x.png', 'png');

    return app(PaymentReceiptService::class)->receive($store, $contact, 'wamid.' . uniqid(), 'image/png', 'payment_receipts/x.png', 3);
}

describe('siguiente paso de activación (vista del taller)', function () {
    it('guía cada etapa con el botón exacto, según el estado real', function () {
        $store = billingStore(Store::STATUS_PENDING, null);
        expect(StoreActivationStatus::nextStep($store))->toContain('«Aprobar registro»');

        $store = billingStore(Store::STATUS_PENDING);
        expect(StoreActivationStatus::nextStep($store))->toContain('«Registrar pago»');

        apReceipt($store);
        expect(StoreActivationStatus::nextStep($store))->toContain('pestaña «Comprobantes»');

        $payment = recordPayment($store, $this->admin);
        expect(StoreActivationStatus::nextStep($store))->toContain('pulse «Validar»')
            ->and(StoreActivationStatus::nextStep($store))->toContain('no habilita');

        app(SubscriptionService::class)->validatePayment($payment, $this->admin, 'ok');
        expect(StoreActivationStatus::nextStep($store))->toContain('«Activar suscripción»');

        app(SubscriptionService::class)->activate($store, $payment->fresh(), $this->admin);
        expect(StoreActivationStatus::nextStep($store->fresh()))->toContain('pulse «Habilitar»');

        app(\App\Services\Admin\StoreAdminService::class)->enable($store->fresh(), $this->admin);
        expect(StoreActivationStatus::nextStep($store->fresh()))->toContain('Operando con suscripción pagada');
    });

    it('rechazado: no admite pagos; demo sin la regla de pago advierte que no basta', function () {
        expect(StoreActivationStatus::nextStep(billingStore(Store::STATUS_INACTIVE, Store::REVIEW_REJECTED)))->toContain('rechazada');

        enforcePaymentRule(false);
        expect(StoreActivationStatus::nextStep(billingStore(Store::STATUS_PENDING)))->toContain('«Conceder demo» no basta');
    });

    it('la vista del taller muestra el estado comercial y el siguiente paso', function () {
        $store = billingStore(Store::STATUS_PENDING);

        Livewire::test(ViewStore::class, ['record' => $store->getRouteKey()])
            ->assertSee('Estado comercial y activación')
            ->assertSee('Siguiente paso')
            ->assertSee('Registre el pago en la pestaña «Pagos»');
    });

    it('el texto de «Conceder demo» refleja la regla vigente', function () {
        enforcePaymentRule(false);
        expect(\App\Filament\Resources\Stores\StoreAdminActions::grantDemo()->getModalDescription())
            ->toContain('SOLO opera si además tiene una suscripción vigente');

        enforcePaymentRule(true);
        expect(\App\Filament\Resources\Stores\StoreAdminActions::grantDemo()->getModalDescription())
            ->toContain('OPERA SIN PAGO');
    });
});

describe('pestaña Comprobantes', function () {
    it('registrar el pago desde el comprobante lo vincula y el pago queda recibido', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $receipt = apReceipt($store);

        apRelation(PaymentReceiptsRelationManager::class, $store)
            ->callAction(TestAction::make('registerPaymentFromReceipt')->table($receipt), [
                'plan_code' => 'plan_30d', 'amount' => '150000', 'currency' => 'COP', 'method' => 'transferencia',
                'reference' => 'TRX-123', 'received_at' => now('America/Bogota')->toDateString(),
            ])
            ->assertHasNoActionErrors();

        $payment = SubscriptionPayment::sole();
        expect($payment->status)->toBe(SubscriptionPayment::STATUS_RECEIVED)
            ->and($receipt->fresh()->subscription_payment_id)->toBe($payment->id)
            ->and($store->fresh()->canOperateWorkshop())->toBeFalse();

        apRelation(PaymentReceiptsRelationManager::class, $store)
            ->assertActionHidden(TestAction::make('registerPaymentFromReceipt')->table($receipt->fresh()))
            ->assertActionHidden(TestAction::make('rejectReceipt')->table($receipt->fresh()));
    });

    it('rechazar exige motivo', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $receipt = apReceipt($store);

        apRelation(PaymentReceiptsRelationManager::class, $store)
            ->callAction(TestAction::make('rejectReceipt')->table($receipt), ['reason' => ''])
            ->assertHasActionErrors(['reason' => 'required']);

        apRelation(PaymentReceiptsRelationManager::class, $store)
            ->callAction(TestAction::make('rejectReceipt')->table($receipt), ['reason' => 'Ilegible'])
            ->assertHasNoActionErrors();

        expect($receipt->fresh()->status)->toBe(PaymentReceipt::STATUS_REJECTED);
    });

    it('«Registrar pago» de la pestaña Pagos permite elegir el comprobante pendiente', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $receipt = apReceipt($store);

        apRelation(PaymentsRelationManager::class, $store)
            ->callAction(TestAction::make('recordPayment')->table(), [
                'receipt_id' => $receipt->id, 'plan_code' => 'plan_30d', 'amount' => '150000', 'currency' => 'COP',
                'method' => 'efectivo', 'received_at' => now('America/Bogota')->toDateString(),
            ])
            ->assertHasNoActionErrors();

        expect($receipt->fresh()->status)->toBe(PaymentReceipt::STATUS_LINKED);
    });

    it('solo el superadmin ve la pestaña', function () {
        $store = billingStore(Store::STATUS_PENDING);
        $this->actingAs(\App\Models\User::factory()->create(['is_super_admin' => false, 'store_id' => $store->id]));

        expect(PaymentReceiptsRelationManager::canViewForRecord($store, ViewStore::class))->toBeFalse();
    });
});

describe('instrucciones de pago en Configuración de la plataforma', function () {
    it('se guardan, se auditan sin valores y el bot las usa; vacío las quita', function () {
        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('workshops.workshop_payment_instructions', "  Suscripción mensual: consulte el valor con el equipo.  ")
            ->call('saveWorkshops');

        expect(PlatformSettings::workshopPaymentInstructions())->toBe('Suscripción mensual: consulte el valor con el equipo.')
            ->and(PlatformSettingAudit::where('section', PlatformSettingAudit::SECTION_WORKSHOPS)->sole()->changed_fields)->toBe(['workshop_payment_instructions']);

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('workshops.workshop_payment_instructions', '')
            ->call('saveWorkshops');

        expect(PlatformSettings::workshopPaymentInstructions())->toBeNull()
            ->and(WhatsAppPlatformSetting::current()->workshop_payment_instructions)->toBeNull();
    });
});
