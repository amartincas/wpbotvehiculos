<?php

use App\Filament\Resources\Stores\Pages\CreateStore;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Stores\Pages\ListStores;
use App\Filament\Resources\Stores\Pages\ViewStore;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Admin\StoreAdminService;
use App\Services\Registration\RegistrationApprovalNotifier;
use App\Services\Registration\WorkshopRegistrationService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

const RA_PHONE = '573001234567';

beforeEach(function () {
    Queue::fake();
    config(['services.whatsapp.graph_version' => 'v20.0', 'subscriptions.enforce_payment_rule' => true]);
    $this->metaOk = true;
    Http::fake(['graph.facebook.com/*' => fn () => $this->metaOk
        ? Http::response(['messages' => [['id' => 'wamid.out.' . uniqid('', true)]]])
        : Http::response(['error' => ['message' => 'boom', 'code' => 131026]], 400)]);

    $this->admin = User::factory()->create(['is_super_admin' => true]);
});

function raTemplate(array $overrides = []): WhatsAppTemplate
{
    return WhatsAppTemplate::create([
        'name' => 'registro_aprobado',
        'body_preview' => RegistrationApprovalNotifier::SUGGESTED_BODY,
        'language' => 'es_CO',
        'type' => 'utility',
        'purpose' => WhatsAppTemplate::PURPOSE_REGISTRATION_APPROVED,
        'meta_status' => WhatsAppTemplate::META_APPROVED,
        'parameters_map' => ['1' => 'person_name', '2' => 'store_name'],
        ...$overrides,
    ]);
}

/** Taller registrado por WhatsApp (etapas 3–4), pendiente de revisión. */
function raWhatsAppStore(): Store
{
    $service = app(WorkshopRegistrationService::class);
    $draft = $service->propose(RA_PHONE, ['workshop_name' => 'Taller El Pistón', 'city' => 'Cali', 'person_name' => 'Ana Gómez']);

    return $service->confirm(RA_PHONE, $draft['nonce'], 1, 'wamid.c')->store;
}

function raTemplatesSentTo(string $phone): Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === $phone && ($r->data()['type'] ?? null) === 'template')
        ->map(fn ($p) => $p[0]->data())->values();
}

describe('aviso de aprobación', function () {
    it('registro por WhatsApp: aprobar envía la plantilla al solicitante con sus variables y no habilita el taller', function () {
        raTemplate();
        $store = raWhatsAppStore();

        app(StoreAdminService::class)->approve($store, $this->admin);

        $sent = raTemplatesSentTo(RA_PHONE)->sole();
        expect($sent['template']['name'])->toBe('registro_aprobado')
            ->and($sent['template']['language']['code'])->toBe('es_CO')
            ->and(array_column($sent['template']['components'][0]['parameters'], 'text'))->toBe(['Ana Gómez', 'Taller El Pistón'])
            ->and($store->fresh()->isApproved())->toBeTrue()
            ->and($store->fresh()->status)->toBe(Store::STATUS_PENDING)
            ->and($store->fresh()->canOperateWorkshop())->toBeFalse();

        $message = WhatsAppMessage::where('customer_phone', RA_PHONE)->where('content', RegistrationApprovalNotifier::SUGGESTED_BODY)->sole();
        expect($message->context_key)->toBe('guest')
            ->and($message->role)->toBe('assistant');
    });

    it('se envía solo después del commit; si la transacción externa se revierte, no se envía', function () {
        raTemplate();
        $store = raWhatsAppStore();

        DB::beginTransaction();
        app(StoreAdminService::class)->approve($store, $this->admin);
        expect(raTemplatesSentTo(RA_PHONE))->toHaveCount(0);
        DB::commit();
        expect(raTemplatesSentTo(RA_PHONE))->toHaveCount(1);

        $other = Store::factory()->create(['status' => Store::STATUS_PENDING, 'review_decision' => null]);
        $other->forceFill(['registered_by_contact_id' => $store->registered_by_contact_id])->saveQuietly();

        DB::beginTransaction();
        app(StoreAdminService::class)->approve($other, $this->admin);
        DB::rollBack();

        expect(raTemplatesSentTo(RA_PHONE))->toHaveCount(1)
            ->and($other->fresh()->review_decision)->toBeNull();
    });

    it('sin plantilla aprobada: la aprobación se hace y no se envía nada', function (?array $template) {
        if ($template !== null) {
            raTemplate($template);
        }
        $store = raWhatsAppStore();
        Http::fake(); // reinicia el registro de envíos
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.x']]])]);

        app(StoreAdminService::class)->approve($store, $this->admin);

        expect($store->fresh()->isApproved())->toBeTrue()
            ->and(raTemplatesSentTo(RA_PHONE))->toHaveCount(0);
    })->with([
        'sin plantilla' => [null],
        'pendiente en Meta' => [['meta_status' => WhatsAppTemplate::META_PENDING]],
        'pausada' => [['meta_status' => WhatsAppTemplate::META_PAUSED]],
        'otro uso' => [['purpose' => WhatsAppTemplate::PURPOSE_WORK_ORDER_REPORT]],
    ]);

    it('la plantilla de este uso solo puede ser utility', function () {
        expect(fn () => raTemplate(['type' => 'marketing']))->toThrow(InvalidArgumentException::class);
    });

    it('fallo de Meta: la aprobación se conserva y el fallo queda registrado', function () {
        raTemplate();
        $store = raWhatsAppStore();
        $this->metaOk = false;
        Log::spy();

        $approved = app(StoreAdminService::class)->approve($store, $this->admin);

        expect($approved->isApproved())->toBeTrue()
            ->and($store->fresh()->isApproved())->toBeTrue()
            ->and(WhatsAppMessage::where('customer_phone', RA_PHONE)->where('content', RegistrationApprovalNotifier::SUGGESTED_BODY)->sole()->delivery_status)->toBe('failed');

        Log::shouldHaveReceived('warning')->with('REGISTRATION_APPROVED_NOT_DELIVERED', Mockery::on(fn ($ctx) => $ctx['store_id'] === $store->id))->once();
    });

    it('una excepción al enviar tampoco revierte la aprobación', function () {
        raTemplate();
        $store = raWhatsAppStore();
        Http::fake(['graph.facebook.com/*' => fn () => throw new RuntimeException('red caída')]);

        app(StoreAdminService::class)->approve($store, $this->admin);

        expect($store->fresh()->isApproved())->toBeTrue();
    });

    it('talleres creados por otros mecanismos no reciben el aviso', function () {
        raTemplate();
        $panel = app(StoreAdminService::class)->createByAdmin(['name' => 'Taller del Panel'], $this->admin);
        $legacyPending = Store::factory()->create(['status' => Store::STATUS_PENDING, 'review_decision' => null]);
        $legacyActive = Store::factory()->create(['status' => Store::STATUS_ACTIVE, 'review_decision' => null]);

        app(StoreAdminService::class)->approve($legacyPending, $this->admin);
        app(StoreAdminService::class)->approve($legacyActive, $this->admin, 'Regularización');

        expect($panel->isApproved())->toBeTrue()
            ->and($legacyPending->fresh()->isApproved())->toBeTrue()
            ->and(Http::recorded(fn (HttpRequest $r) => ($r->data()['type'] ?? null) === 'template'))->toHaveCount(0)
            ->and(app(RegistrationApprovalNotifier::class)->notify($legacyPending))->toBe(RegistrationApprovalNotifier::NOT_WHATSAPP_REGISTRATION);
    });

    it('rechazar no envía el aviso de aprobación', function () {
        raTemplate();
        $store = raWhatsAppStore();

        app(StoreAdminService::class)->reject($store, $this->admin, 'Datos incompletos');

        expect(raTemplatesSentTo(RA_PHONE))->toHaveCount(0);
    });

    it('aprobar desde el panel también avisa al solicitante', function () {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin);
        raTemplate();
        $store = raWhatsAppStore();

        Livewire::test(ViewStore::class, ['record' => $store->getRouteKey()])
            ->callAction('approveRegistration', ['reason' => ''])
            ->assertHasNoActionErrors();

        expect($store->fresh()->isApproved())->toBeTrue()
            ->and(raTemplatesSentTo(RA_PHONE))->toHaveCount(1);
    });
});

describe('Filament', function () {
    beforeEach(function () {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    });

    it('la tabla muestra ciudad y solicitante al superadmin', function () {
        $this->actingAs($this->admin);
        $whatsapp = raWhatsAppStore();
        $panel = app(StoreAdminService::class)->createByAdmin(['name' => 'Taller del Panel', 'city' => 'Bogotá'], $this->admin);

        Livewire::test(ListStores::class)
            ->assertCanRenderTableColumn('city')
            ->assertCanRenderTableColumn('registeredBy.phone')
            ->assertTableColumnStateSet('city', 'Cali', $whatsapp)
            ->assertTableColumnStateSet('registeredBy.phone', RA_PHONE, $whatsapp)
            ->assertTableColumnStateSet('city', 'Bogotá', $panel)
            ->assertSee('Ana Gómez')
            ->searchTable('Cali')
            ->assertCanSeeTableRecords([$whatsapp])
            ->assertCanNotSeeTableRecords([$panel]);
    });

    it('un usuario de taller ve la ciudad pero no el solicitante', function () {
        $store = raWhatsAppStore();
        $this->actingAs(User::factory()->create(['store_id' => $store->id, 'is_super_admin' => false]));

        Livewire::test(ListStores::class)
            ->assertCanRenderTableColumn('city')
            ->assertTableColumnHidden('registeredBy.phone');
    });

    it('la vista del taller (formulario en solo lectura) muestra la ciudad', function () {
        $this->actingAs($this->admin);
        $store = raWhatsAppStore();

        Livewire::test(ViewStore::class, ['record' => $store->getRouteKey()])
            ->assertSchemaStateSet(['city' => 'Cali']);
    });

    it('la ciudad se captura al crear y se edita sin tocar estado ni revisión', function () {
        $this->actingAs($this->admin);

        Livewire::test(CreateStore::class)
            ->fillForm(['name' => 'Taller del Panel', 'city' => 'Bogotá', 'personality_type' => 'asesor', 'system_prompt' => 'Asistente'])
            ->call('create')
            ->assertHasNoFormErrors();

        $store = Store::where('name', 'Taller del Panel')->sole();
        expect($store->city)->toBe('Bogotá');

        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])
            ->assertFormFieldExists('city')
            ->assertFormFieldDoesNotExist('status')
            ->assertFormFieldDoesNotExist('registered_by_contact_id')
            ->fillForm(['city' => 'Medellín'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($store->fresh()->city)->toBe('Medellín')
            ->and($store->fresh()->status)->toBe(Store::STATUS_PENDING)
            ->and($store->fresh()->isApproved())->toBeTrue();
    });

    it('la ciudad no admite más de 100 caracteres', function () {
        $this->actingAs($this->admin);
        $store = raWhatsAppStore();

        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])
            ->fillForm(['city' => str_repeat('a', 101)])
            ->call('save')
            ->assertHasFormErrors(['city' => 'max']);
    });
});
