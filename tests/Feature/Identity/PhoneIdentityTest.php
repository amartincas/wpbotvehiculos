<?php

/*
 * Identidad por teléfono normalizado, independiente de User: un teléfono
 * puede ser personal de varios talleres, propietario, ambos o ninguno.
 */

use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\StoreSubscription;
use App\Models\User;
use App\Services\Conversations\ConversationContext;
use App\Services\Identity\ConsentService;
use App\Services\Identity\IdentityService;
use Illuminate\Database\QueryException;

beforeEach(function () {
    $this->identity = app(IdentityService::class);
    $this->phone = '573001112233';
});

function contextKeys(array $contexts): array
{
    return array_map(fn (ConversationContext $c) => $c->key(), $contexts);
}

it('normaliza el teléfono: el mismo número con formato distinto es la misma identidad', function () {
    $store = Store::factory()->create();
    StoreManager::create(['store_id' => $store->id, 'phone' => '+57 300 111-2233', 'name' => 'Mecánico']);

    expect(StoreManager::value('phone'))->toBe($this->phone)
        ->and(Contact::where('phone', $this->phone)->count())->toBe(1)
        ->and($this->identity->resolve('+57 (300) 111 2233')->belongsToWorkshop($store->id))->toBeTrue();
});

it('una sola identidad por teléfono (índice único) aunque se cree desde varios caminos', function () {
    $a = $this->identity->contactFor($this->phone);
    $b = $this->identity->contactFor('+57 300 111 2233');
    $this->identity->registerOwner($this->phone);

    expect($a->id)->toBe($b->id)
        ->and(Contact::count())->toBe(1)
        ->and(fn () => Contact::query()->insert(['phone' => $this->phone, 'created_at' => now(), 'updated_at' => now()]))
        ->toThrow(QueryException::class);
});

it('rechaza teléfonos inválidos y el número central como teléfono de encargado', function () {
    $store = Store::factory()->create();

    expect(fn () => StoreManager::create(['store_id' => $store->id, 'phone' => '123', 'name' => 'x']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => StoreManager::create(['store_id' => $store->id, 'phone' => \Tests\TestCase::CENTRAL_DISPLAY_PHONE, 'name' => 'x']))
        ->toThrow(InvalidArgumentException::class);
});

it('un teléfono puede pertenecer a varios talleres', function () {
    $a = Store::factory()->subscribed()->create(['name' => 'Taller A']);
    $b = Store::factory()->subscribed()->create(['name' => 'Taller B']);
    StoreManager::create(['store_id' => $a->id, 'phone' => $this->phone, 'name' => 'Mecánico']);
    StoreManager::create(['store_id' => $b->id, 'phone' => $this->phone, 'name' => 'Encargado']);

    $identity = $this->identity->resolve($this->phone);

    expect($identity->workshops()->pluck('id')->all())->toBe([$a->id, $b->id])
        ->and($identity->roles())->toBe(['workshop'])
        ->and($identity->isUnregistered())->toBeFalse()
        ->and(contextKeys($this->identity->availableContexts($identity)))->toBe(["store:{$a->id}", "store:{$b->id}"])
        ->and(Contact::count())->toBe(1);
});

it('un teléfono puede ser mecánico y propietario a la vez', function () {
    $store = Store::factory()->subscribed()->create();
    StoreManager::create(['store_id' => $store->id, 'phone' => $this->phone, 'name' => 'Mecánico']);
    $this->identity->registerOwner($this->phone, 'Ana');

    $identity = $this->identity->resolve($this->phone);

    expect($identity->roles())->toBe(['workshop', 'owner'])
        ->and($identity->isRegisteredOwner())->toBeTrue()
        ->and(contextKeys($this->identity->availableContexts($identity)))->toBe(["store:{$store->id}", 'owner']);
});

it('un propietario se registra sin cuenta de panel y el registro es idempotente', function () {
    $first = $this->identity->registerOwner($this->phone, 'Ana');
    $this->travel(1)->days();
    $again = $this->identity->registerOwner($this->phone, 'Otro nombre');

    expect($again->id)->toBe($first->id)
        ->and($again->owner_registered_at->equalTo($first->owner_registered_at))->toBeTrue()
        ->and($again->name)->toBe('Ana')
        ->and(User::count())->toBe(0);
});

it('un teléfono sin registro solo tiene el contexto de contacto', function () {
    $identity = $this->identity->resolve($this->phone);

    expect($identity->isUnregistered())->toBeTrue()
        ->and($identity->roles())->toBe([])
        ->and(contextKeys($this->identity->availableContexts($identity)))->toBe(['guest']);
});

it('un encargado inactivo o un taller no operable no aportan contexto', function () {
    $inactiveMembership = Store::factory()->subscribed()->create();
    $inactiveStore = Store::factory()->subscribed()->inactive()->create();
    $withoutSubscription = Store::factory()->create();
    StoreManager::create(['store_id' => $inactiveMembership->id, 'phone' => $this->phone, 'name' => 'x', 'is_active' => false]);
    StoreManager::create(['store_id' => $inactiveStore->id, 'phone' => $this->phone, 'name' => 'x']);
    StoreManager::create(['store_id' => $withoutSubscription->id, 'phone' => $this->phone, 'name' => 'x']);

    $identity = $this->identity->resolve($this->phone);

    expect($identity->belongsToWorkshop($inactiveMembership->id))->toBeFalse()
        ->and($identity->belongsToWorkshop($withoutSubscription->id))->toBeTrue()
        ->and($identity->operableWorkshops())->toHaveCount(0)
        ->and(contextKeys($this->identity->availableContexts($identity)))->toBe(['guest']);
});

it('authorizeContext solo concede contextos del propio teléfono', function () {
    $own = Store::factory()->subscribed()->create();
    $foreign = Store::factory()->subscribed()->create();
    StoreManager::create(['store_id' => $own->id, 'phone' => $this->phone, 'name' => 'x']);
    $identity = $this->identity->resolve($this->phone);

    expect($this->identity->authorizeContext($identity, "store:{$own->id}")?->key())->toBe("store:{$own->id}")
        ->and($this->identity->authorizeContext($identity, "store:{$foreign->id}"))->toBeNull()
        ->and($this->identity->authorizeContext($identity, 'owner'))->toBeNull()
        ->and($this->identity->authorizeContext($identity, 'store:abc'))->toBeNull();
});

describe('suscripción', function () {
    it('es independiente del estado: operar exige estado operativo Y suscripción vigente (también en demo)', function () {
        $store = Store::factory()->create(['status' => 'demo']);
        expect($store->isOperational())->toBeTrue()
            ->and($store->canOperateWorkshop())->toBeFalse();

        StoreSubscription::create(['store_id' => $store->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(7), 'notes' => 'Prueba']);
        expect($store->canOperateWorkshop())->toBeTrue();

        \App\Services\Admin\AuditedWrite::run(\App\Services\Admin\AuditedWrite::STORE, fn () => $store->update(['status' => 'inactive']));
        expect($store->fresh()->canOperateWorkshop())->toBeFalse();
    });

    it('vigencia: cancelada, futura o vencida no habilitan', function () {
        $store = Store::factory()->create();
        StoreSubscription::create(['store_id' => $store->id, 'starts_at' => now()->subMonth(), 'ends_at' => now()->subDay()]);
        StoreSubscription::create(['store_id' => $store->id, 'starts_at' => now()->addDay(), 'ends_at' => now()->addMonth()]);
        StoreSubscription::create(['store_id' => $store->id, 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(), 'status' => StoreSubscription::STATUS_CANCELLED]);

        expect($store->hasActiveSubscription())->toBeFalse()
            ->and($store->hasActiveSubscription(now()->addDays(2)))->toBeTrue();
    });

    it('rechaza un periodo con fin anterior al inicio', function () {
        $store = Store::factory()->create();

        expect(fn () => StoreSubscription::create(['store_id' => $store->id, 'starts_at' => now(), 'ends_at' => now()->subDay()]))
            ->toThrow(InvalidArgumentException::class);
    });

    it('al vencer no borra datos ni cambia el estado, y el propietario conserva su acceso', function () {
        $store = Store::factory()->subscribed(days: 1)->create();
        StoreManager::create(['store_id' => $store->id, 'phone' => $this->phone, 'name' => 'Mecánico']);
        $this->identity->registerOwner($this->phone);
        $conversation = \App\Models\Conversation::forContext(ConversationContext::workshop($store), $this->phone);

        expect(contextKeys($this->identity->availableContexts($this->identity->resolve($this->phone))))
            ->toBe(["store:{$store->id}", 'owner']);

        $this->travel(3)->days();

        expect(contextKeys($this->identity->availableContexts($this->identity->resolve($this->phone))))->toBe(['owner'])
            ->and($store->fresh()->status)->toBe('active')
            ->and(\App\Models\Conversation::whereKey($conversation->id)->exists())->toBeTrue()
            ->and(StoreManager::where('store_id', $store->id)->exists())->toBeTrue()
            ->and(StoreSubscription::where('store_id', $store->id)->exists())->toBeTrue();
    });
});

describe('consentimiento', function () {
    it('tener el teléfono no es consentimiento', function () {
        $store = Store::factory()->create();
        StoreManager::create(['store_id' => $store->id, 'phone' => $this->phone, 'name' => 'x']);
        $this->identity->registerOwner($this->phone);

        expect(app(ConsentService::class)->hasConsent($this->phone, ContactConsent::PURPOSE_WORK_NOTIFICATIONS))->toBeFalse();
    });

    it('se otorga y revoca con registros verificables; vale el último', function () {
        $consents = app(ConsentService::class);
        $admin = User::factory()->create(['is_super_admin' => true]);

        $consents->grant($this->phone, ContactConsent::PURPOSE_WORK_NOTIFICATIONS, ContactConsent::SOURCE_WHATSAPP, 'wamid.consent.1');
        expect($consents->hasConsent('+57 300 111 2233', ContactConsent::PURPOSE_WORK_NOTIFICATIONS))->toBeTrue();

        $consents->revoke($this->phone, ContactConsent::PURPOSE_WORK_NOTIFICATIONS, ContactConsent::SOURCE_PANEL, 'llamada', $admin);
        expect($consents->hasConsent($this->phone, ContactConsent::PURPOSE_WORK_NOTIFICATIONS))->toBeFalse();

        $records = ContactConsent::orderBy('id')->get();
        expect($records)->toHaveCount(2)
            ->and($records[0]->only(['granted', 'source', 'reference']))->toBe(['granted' => true, 'source' => 'whatsapp', 'reference' => 'wamid.consent.1'])
            ->and($records[1]->recorded_by_user_id)->toBe($admin->id)
            ->and($records[0]->created_at)->not->toBeNull();
    });

    it('los registros no se modifican ni se borran', function () {
        $record = app(ConsentService::class)->grant($this->phone, ContactConsent::PURPOSE_WORK_NOTIFICATIONS, ContactConsent::SOURCE_WHATSAPP);

        expect(fn () => $record->update(['granted' => false]))->toThrow(LogicException::class)
            ->and(fn () => $record->delete())->toThrow(LogicException::class);
    });

    it('rechaza propósitos desconocidos', function () {
        expect(fn () => app(ConsentService::class)->grant($this->phone, 'marketing_masivo', ContactConsent::SOURCE_PANEL))
            ->toThrow(InvalidArgumentException::class);
    });
});
