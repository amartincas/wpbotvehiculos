<?php

use App\Filament\Pages\Auth\CustomRegister;
use App\Filament\Resources\Stores\StoreResource;
use App\Livewire\WhatsAppChatCenter;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

describe('acceso al panel', function () {
    it('permite al superadmin', function () {
        $user = User::factory()->create(['is_super_admin' => true]);

        expect($user->canAccessPanel(Filament::getPanel('admin')))->toBeTrue();
    });

    it('permite a usuarios de stores activos o demo', function (string $status) {
        $user = User::factory()->create(['store_id' => Store::factory()->create(['status' => $status])->id]);

        expect($user->canAccessPanel(Filament::getPanel('admin')))->toBeTrue();
    })->with(['active', 'demo']);

    it('bloquea usuarios de stores inactivos y sin store', function () {
        $inactive = User::factory()->create(['store_id' => Store::factory()->inactive()->create()->id]);
        $orphan = User::factory()->create(['store_id' => null]);

        expect($inactive->canAccessPanel(Filament::getPanel('admin')))->toBeFalse()
            ->and($orphan->canAccessPanel(Filament::getPanel('admin')))->toBeFalse();
    });

    it('responde 403 a un usuario de store inactivo que intenta entrar', function () {
        $this->actingAs(User::factory()->create(['store_id' => Store::factory()->inactive()->create()->id]));

        $this->get('/')->assertForbidden();
    });
});

describe('registro público', function () {
    it('crea el store inactivo y no deja sesión abierta', function () {
        Livewire::test(CustomRegister::class)
            ->fillForm([
                'name' => 'Dueña',
                'email' => 'duena@example.com',
                'store_name' => 'Arepas Doña Ana',
                'password' => 'password-segura-123',
                'passwordConfirmation' => 'password-segura-123',
            ])
            ->call('register')
            ->assertHasNoFormErrors()
            ->assertRedirect(Filament::getLoginUrl());

        $store = Store::where('name', 'Arepas Doña Ana')->firstOrFail();
        expect($store->status)->toBe('inactive');
        $this->assertGuest();
    });

    it('un store creado sin estado explícito nace inactivo', function () {
        expect(Store::create(['name' => 'Nuevo'])->fresh()->status)->toBe('inactive');
    });
});

describe('StoreResource', function () {
    it('solo el superadmin crea o borra stores', function () {
        $store = Store::factory()->create();

        $this->actingAs(User::factory()->create(['store_id' => $store->id]));
        expect(StoreResource::canCreate())->toBeFalse()
            ->and(StoreResource::canDelete($store))->toBeFalse()
            ->and(StoreResource::canDeleteAny())->toBeFalse();

        $this->actingAs(User::factory()->create(['is_super_admin' => true]));
        expect(StoreResource::canCreate())->toBeTrue()
            ->and(StoreResource::canDelete($store))->toBeTrue();
    });
});

describe('plantillas de la plataforma desde el chat', function () {
    beforeEach(function () {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);

        $this->storeA = Store::factory()->create();
        $this->approved = WhatsAppTemplate::create(['name' => 'saludo', 'body_preview' => 'Hola', 'language' => 'es_CO', 'meta_status' => WhatsAppTemplate::META_APPROVED]);
        $this->pending = WhatsAppTemplate::create(['name' => 'sin_aprobar', 'body_preview' => 'Hola', 'language' => 'es_CO']);
    });

    it('un taller envía una plantilla aprobada por el número central', function () {
        $this->actingAs(User::factory()->create(['store_id' => $this->storeA->id]));

        Livewire::test(WhatsAppChatCenter::class)->call('sendTemplate', $this->approved->id, [], '573001112233');

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/' . \Tests\TestCase::CENTRAL_PHONE_NUMBER_ID . '/messages')
            && $request->hasHeader('Authorization', 'Bearer ' . \Tests\TestCase::CENTRAL_ACCESS_TOKEN)
            && $request->data()['to'] === '573001112233');
    });

    it('una plantilla no aprobada por Meta no se puede enviar', function () {
        $this->actingAs(User::factory()->create(['store_id' => $this->storeA->id]));

        expect(fn () => Livewire::test(WhatsAppChatCenter::class)->call('sendTemplate', $this->pending->id, [], '573001112233'))
            ->toThrow(ModelNotFoundException::class);

        Http::assertNothingSent();
    });

    it('solo el superadmin administra las plantillas', function () {
        $this->actingAs(User::factory()->create(['store_id' => $this->storeA->id]));
        expect(\App\Filament\Resources\WhatsAppTemplateResource::canAccess())->toBeFalse();

        $this->actingAs(User::factory()->create(['is_super_admin' => true]));
        expect(\App\Filament\Resources\WhatsAppTemplateResource::canAccess())->toBeTrue();
    });
});

describe('formulario del store (columnas wa_* heredadas)', function () {
    it('el formulario ya no expone credenciales por taller ni el token heredado', function () {
        $store = Store::factory()->create(['wa_access_token' => 'token-secreto']);
        $this->actingAs(User::factory()->create(['is_super_admin' => true]));

        $component = Livewire::test(\App\Filament\Resources\Stores\Pages\EditStore::class, ['record' => $store->getRouteKey()]);

        expect(json_encode($component->instance()->data))->not->toContain('token-secreto')
            ->and($component->html())->not->toContain('token-secreto')
            ->and($component->html())->not->toContain('data.wa_phone_number_id');

        $component->fillForm(['system_prompt' => 'Instrucciones nuevas'])->call('save')->assertHasNoFormErrors();

        // La columna heredada no se borra ni se modifica.
        expect($store->fresh()->system_prompt)->toBe('Instrucciones nuevas')
            ->and($store->fresh()->wa_access_token)->toBe('token-secreto');
    });

    it('un usuario de store no puede cambiar columnas heredadas ni el estado manipulando la petición', function () {
        $store = Store::factory()->create(['status' => 'active', 'wa_phone_number_id' => 'pnid_original', 'wa_access_token' => 'token-secreto']);
        $this->actingAs(User::factory()->create(['store_id' => $store->id]));

        $component = Livewire::test(\App\Filament\Resources\Stores\Pages\EditStore::class, ['record' => $store->getRouteKey()]);
        expect($component->html())->not->toContain('token-secreto');

        $component
            ->set('data.status', 'demo')
            ->set('data.wa_phone_number_id', 'pnid_secuestrado')
            ->set('data.wa_access_token', 'token-atacante')
            ->set('data.system_prompt', 'Instrucciones nuevas')
            ->call('save');

        $fresh = $store->fresh();
        expect($fresh->system_prompt)->toBe('Instrucciones nuevas')
            ->and($fresh->status)->toBe('active')
            ->and($fresh->wa_phone_number_id)->toBe('pnid_original')
            ->and($fresh->wa_access_token)->toBe('token-secreto');
    });

    it('un usuario de store no puede abrir el store de otro', function () {
        $own = Store::factory()->create();
        $other = Store::factory()->create();
        $this->actingAs(User::factory()->create(['store_id' => $own->id]));

        $this->get(StoreResource::getUrl('edit', ['record' => $other]))->assertNotFound();
    });
});

describe('suscripciones del taller (gestión manual)', function () {
    beforeEach(function () {
        $this->store = Store::factory()->create();
    });

    it('el superadmin registra un periodo de suscripción desde el taller', function () {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($admin);

        Livewire::test(\App\Filament\Resources\Stores\RelationManagers\SubscriptionsRelationManager::class, [
            'ownerRecord' => $this->store,
            'pageClass' => \App\Filament\Resources\Stores\Pages\EditStore::class,
        ])
            ->callAction(\Filament\Actions\Testing\TestAction::make('create')->table(), [
                'starts_at' => now()->subDay()->toDateTimeString(),
                'ends_at' => now()->addMonth()->toDateTimeString(),
                'status' => 'active',
                'notes' => 'Pago manual enero',
            ])
            ->assertHasNoFormErrors();

        $subscription = $this->store->subscriptions()->first();
        expect($subscription)->not->toBeNull()
            ->and($subscription->created_by_user_id)->toBe($admin->id)
            ->and($this->store->fresh()->canOperateWorkshop())->toBeTrue();
    });

    it('el usuario del taller ve sus periodos pero no puede crearlos ni editarlos', function () {
        \App\Models\StoreSubscription::create(['store_id' => $this->store->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()]);
        $this->actingAs(User::factory()->create(['store_id' => $this->store->id]));

        Livewire::test(\App\Filament\Resources\Stores\RelationManagers\SubscriptionsRelationManager::class, [
            'ownerRecord' => $this->store,
            'pageClass' => \App\Filament\Resources\Stores\Pages\EditStore::class,
        ])
            ->assertCanSeeTableRecords($this->store->subscriptions)
            ->assertActionHidden(\Filament\Actions\Testing\TestAction::make('create')->table())
            ->assertActionHidden(\Filament\Actions\Testing\TestAction::make('edit')->table($this->store->subscriptions->first()));
    });
});

describe('páginas de plataforma', function () {
    it('el superadmin ve el estado del número central sin exponer el token', function () {
        $this->actingAs(User::factory()->create(['is_super_admin' => true]));

        Livewire::test(\App\Filament\Pages\WhatsAppPlatformSettingsPage::class)
            ->assertSee(\Tests\TestCase::CENTRAL_PHONE_NUMBER_ID)
            ->assertDontSee(\Tests\TestCase::CENTRAL_ACCESS_TOKEN);

        Livewire::test(\App\Filament\Pages\SystemStatusPage::class)
            ->assertSee(\Tests\TestCase::CENTRAL_DISPLAY_PHONE);
    });

    it('la prueba de conexión del número central usa las credenciales de plataforma', function () {
        Http::fake(['graph.facebook.com/*' => Http::response(['display_phone_number' => '+57 300', 'verified_name' => 'Plataforma'])]);
        $this->actingAs(User::factory()->create(['is_super_admin' => true]));

        Livewire::test(\App\Filament\Pages\WhatsAppPlatformSettingsPage::class)
            ->callAction('test_whatsapp_connection');

        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), \Tests\TestCase::CENTRAL_PHONE_NUMBER_ID)
            && $request->hasHeader('Authorization', 'Bearer ' . \Tests\TestCase::CENTRAL_ACCESS_TOKEN));
    });
});
