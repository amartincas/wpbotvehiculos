<?php

/*
 * Etapa 7 — regresión integral del registro de talleres por WhatsApp.
 *
 * Recorre el flujo real (job → agente → GuestTools → vista previa → botones
 * → servicio → aprobación en el panel) con Meta y el proveedor de IA
 * simulados. Verifica idempotencia, aislamiento entre remitentes,
 * vencimiento, consentimiento, auditoría, que aprobar no habilita el taller
 * y la recuperación ante la carrera en la referencia única.
 */

use App\Filament\Resources\Stores\Pages\EditStore;
use App\Jobs\ProcessWhatsAppMessage;
use App\Models\ContactConsent;
use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\StoreManager;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Services\Admin\AdminActionException;
use App\Services\Admin\StoreAdminService;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\AI\Tools\GuestTools;
use App\Services\Identity\IdentityService;
use App\Services\Registration\RegistrationApprovalNotifier;
use App\Services\Registration\RegistrationResult;
use App\Services\Registration\WorkshopRegistrationService;
use Filament\Facades\Filament;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\ScriptedAIProvider;

const E2E_A = '573001234567';
const E2E_B = '573007654321';
const E2E_ADMIN = '573008880001';

beforeEach(function () {
    Queue::fake();
    config(['ai.agent.primary.api_key' => 'sk-test', 'services.whatsapp.graph_version' => 'v20.0', 'subscriptions.enforce_payment_rule' => true]);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out.' . uniqid('', true)]]])]);

    $this->admin = User::factory()->create(['is_super_admin' => true, 'whatsapp' => E2E_ADMIN]);
    $this->registrations = app(WorkshopRegistrationService::class);

    WhatsAppTemplate::create([
        'name' => 'registro_aprobado', 'body_preview' => RegistrationApprovalNotifier::SUGGESTED_BODY, 'language' => 'es_CO',
        'type' => 'utility', 'purpose' => WhatsAppTemplate::PURPOSE_REGISTRATION_APPROVED, 'meta_status' => WhatsAppTemplate::META_APPROVED,
        'parameters_map' => ['1' => 'person_name', '2' => 'store_name'],
    ]);
});

function e2eSay(string $phone, string $body, ?array $proposal = null): void
{
    $script = $proposal === null
        ? [ScriptedAIProvider::text('¿Cómo se llama tu taller, en qué ciudad está y cuál es tu nombre?')]
        : [ScriptedAIProvider::tool(GuestTools::PROPOSE_REGISTRATION, $proposal), ScriptedAIProvider::text('Revisa la vista previa.')];
    app()->instance(AIProviderInterface::class, new ScriptedAIProvider('openai', ...$script));

    app()->call([new ProcessWhatsAppMessage($phone, $body, 'wamid.' . uniqid('', true), 'text'), 'handle']);
}

function e2ePress(string $phone, string $replyId, ?string $wamid = null): void
{
    app()->call([new ProcessWhatsAppMessage($phone, null, $wamid ?? 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

/** Ids de los botones de la última vista previa de registro enviada a $phone. */
function e2eLastButtons(string $phone): array
{
    $preview = Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === $phone
        && str_starts_with($r->data()['interactive']['action']['buttons'][0]['reply']['id'] ?? '', 'wsr:'))->last();

    return array_column(array_column($preview[0]->data()['interactive']['action']['buttons'], 'reply'), 'id');
}

function e2eSent(string $phone, ?string $type = null): Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === $phone && ($type === null || ($r->data()['type'] ?? null) === $type))
        ->map(fn ($p) => $p[0]->data())->values();
}

it('flujo completo: propuesta, corrección, nueva propuesta, cancelación, confirmación y aprobación', function () {
    $data = ['workshop_name' => 'Taller El Pistón', 'city' => 'Cali', 'person_name' => 'Ana Gómez'];

    // 1. Pide registrarse: la IA solo pregunta los tres datos.
    e2eSay(E2E_A, 'quiero registrar mi taller');
    expect($this->registrations->draftFor(E2E_A))->toBeNull();

    // 2. Propuesta y vista previa.
    e2eSay(E2E_A, 'El Pistón, en Cali, soy Ana Gómez', $data);
    [, $edit1] = e2eLastButtons(E2E_A);

    // 3. Corregir y nueva propuesta.
    e2ePress(E2E_A, $edit1);
    e2eSay(E2E_A, 'la ciudad es Jamundí', [...$data, 'city' => 'Jamundí']);
    [, , $cancel2] = e2eLastButtons(E2E_A);

    // 4. Cancelar: no queda nada.
    e2ePress(E2E_A, $cancel2);
    expect($this->registrations->draftFor(E2E_A))->toBeNull()->and(Store::count())->toBe(0);

    // 5. Propuesta final y confirmación (dos veces: idempotente).
    e2eSay(E2E_A, 'quiero registrarlo otra vez', [...$data, 'city' => 'Jamundí']);
    [$ok3] = e2eLastButtons(E2E_A);
    e2ePress(E2E_A, $ok3, 'wamid.confirm');
    e2ePress(E2E_A, $ok3, 'wamid.confirm.again');

    $store = Store::sole();
    expect($store->only(['name', 'city', 'status', 'review_decision']))->toBe(['name' => 'Taller El Pistón', 'city' => 'Jamundí', 'status' => 'pending', 'review_decision' => null])
        ->and(StoreManager::where('store_id', $store->id)->pluck('phone')->all())->toBe([E2E_A])
        ->and(ContactConsent::sole()->only(['purpose', 'granted', 'source', 'reference']))
        ->toBe(['purpose' => 'data_processing', 'granted' => true, 'source' => 'whatsapp', 'reference' => 'wamid.confirm'])
        ->and(e2eSent(E2E_ADMIN, 'text'))->toHaveCount(1);

    // Pendiente: el agente lo sabe y no inicia otra solicitud.
    e2eSay(E2E_A, 'quiero registrar otro taller', [...$data, 'workshop_name' => 'Otro']);
    expect(Store::count())->toBe(1)->and($this->registrations->draftFor(E2E_A))->toBeNull();

    // 6. Aprobación: aviso con plantilla; el taller NO se habilita.
    app(StoreAdminService::class)->approve($store, $this->admin);
    $store->refresh();

    expect($store->isApproved())->toBeTrue()
        ->and($store->status)->toBe(Store::STATUS_PENDING)
        ->and($store->canOperateWorkshop())->toBeFalse()
        ->and(e2eSent(E2E_A, 'template'))->toHaveCount(1);

    // Reglas de pago intactas: sin suscripción con pago validado no se habilita.
    expect(fn () => app(StoreAdminService::class)->enable($store, $this->admin))
        ->toThrow(AdminActionException::class, 'suscripción vigente con pago validado');

    // Sin acceso de taller: sigue solo con el contexto de invitado.
    $identity = app(IdentityService::class);
    expect(array_map(fn ($c) => $c->key(), $identity->availableContexts($identity->resolve(E2E_A))))->toBe(['guest']);

    // Auditoría: registro por WhatsApp sin usuario; aprobación por el superadmin.
    expect(StoreAuditEvent::where('store_id', $store->id)->orderBy('id')->get()->map->only(['action', 'source', 'user_id'])->all())->toBe([
        ['action' => StoreAuditEvent::STORE_REGISTERED, 'source' => StoreAuditEvent::SOURCE_WHATSAPP_REGISTRATION, 'user_id' => null],
        ['action' => StoreAuditEvent::STORE_APPROVED, 'source' => StoreAuditEvent::SOURCE_PANEL, 'user_id' => $this->admin->id],
    ]);
});

it('aísla a los remitentes: cada uno confirma solo lo suyo y los botones cruzados no hacen nada', function () {
    e2eSay(E2E_A, 'registro', ['workshop_name' => 'Taller A', 'city' => 'Cali', 'person_name' => 'Ana']);
    e2eSay(E2E_B, 'registro', ['workshop_name' => 'Taller B', 'city' => 'Buga', 'person_name' => 'Beto']);
    [$okA, $editA, $noA] = e2eLastButtons(E2E_A);
    [$okB] = e2eLastButtons(E2E_B);

    e2ePress(E2E_B, $okA);
    e2ePress(E2E_B, $editA);
    e2ePress(E2E_B, $noA);
    expect(Store::count())->toBe(0)
        ->and($this->registrations->draftFor(E2E_A)['status'])->toBe(WorkshopRegistrationService::STATUS_PROPOSED);

    e2ePress(E2E_A, $okA);
    e2ePress(E2E_B, $okB);
    e2ePress(E2E_B, $okA); // nonce ya consumido por A: no revela ni crea nada

    expect(Store::orderBy('id')->get()->map(fn ($s) => [$s->name, $s->registeredBy->phone])->all())
        ->toBe([['Taller A', E2E_A], ['Taller B', E2E_B]])
        ->and(Store::awaitingReview()->registeredByPhone(E2E_A)->pluck('name')->all())->toBe(['Taller A'])
        ->and(Store::awaitingReview()->registeredByPhone(E2E_B)->pluck('name')->all())->toBe(['Taller B']);
});

it('una vista previa vencida no se confirma y se puede volver a proponer', function () {
    e2eSay(E2E_A, 'registro', ['workshop_name' => 'Taller A', 'city' => 'Cali', 'person_name' => 'Ana']);
    [$ok] = e2eLastButtons(E2E_A);
    $this->travel(31)->minutes();

    e2ePress(E2E_A, $ok);
    expect(Store::count())->toBe(0);

    e2eSay(E2E_A, 'registro', ['workshop_name' => 'Taller A', 'city' => 'Cali', 'person_name' => 'Ana']);
    [$ok2] = e2eLastButtons(E2E_A);
    e2ePress(E2E_A, $ok2);
    expect(Store::count())->toBe(1);
});

it('carrera en la referencia única: si otra confirmación gana, responde «ya registrado» sin duplicar', function () {
    $draft = $this->registrations->propose(E2E_A, ['workshop_name' => 'Taller A', 'city' => 'Cali', 'person_name' => 'Ana']);
    $contactId = App\Models\Contact::createOrFirst(['phone' => E2E_A])->id;
    $reference = WorkshopRegistrationService::referenceFor($draft['nonce']);
    $competitor = ['name' => 'Taller A', 'city' => 'Cali', 'status' => 'pending', 'registration_reference' => $reference,
        'registered_by_contact_id' => $contactId, 'timezone' => 'America/Bogota', 'created_at' => now(), 'updated_at' => now()];

    // La confirmación concurrente inserta y "confirma" justo antes de nuestro INSERT
    // (pasó las dos comprobaciones previas): nuestro INSERT choca con el UNIQUE.
    $raced = false;
    Store::creating(function () use (&$raced, $competitor) {
        if (! $raced) {
            $raced = true;
            DB::table('stores')->insert($competitor);
        }
    });
    // Nuestra transacción se revierte (también la fila de la prueba, que
    // comparte conexión); se restaura como la fila ya confirmada por la otra.
    Event::listen(TransactionRolledBack::class, function () use (&$raced, $competitor) {
        if ($raced && DB::table('stores')->where('registration_reference', $competitor['registration_reference'])->doesntExist()) {
            DB::table('stores')->insert($competitor);
        }
    });

    $result = $this->registrations->confirm(E2E_A, $draft['nonce'], 1, 'wamid.race');

    expect($raced)->toBeTrue()
        ->and($result->code)->toBe(RegistrationResult::ALREADY_REGISTERED)
        ->and(Store::count())->toBe(1)
        ->and(StoreManager::count())->toBe(0)  // los efectos de la transacción perdedora se revirtieron
        ->and(ContactConsent::count())->toBe(0)
        ->and(e2eSent(E2E_ADMIN))->toHaveCount(0)
        ->and($this->registrations->draftFor(E2E_A))->not->toBeNull();
});

it('una violación de unicidad ajena a la referencia no se oculta', function () {
    $draft = $this->registrations->propose(E2E_A, ['workshop_name' => 'Taller A', 'city' => 'Cali', 'person_name' => 'Ana']);
    // Referencia ocupada por un taller sin solicitante: no es «ya registrado» por este remitente.
    Store::factory()->create()->forceFill(['registration_reference' => WorkshopRegistrationService::referenceFor($draft['nonce'])])->saveQuietly();

    expect(fn () => $this->registrations->confirm(E2E_A, $draft['nonce'], 1, 'w'))
        ->toThrow(Illuminate\Database\UniqueConstraintViolationException::class);

    expect($this->registrations->draftFor(E2E_A))->not->toBeNull();
});

describe('scopes de solicitud pendiente', function () {
    it('awaitingReview: pendiente y sin decisión; registeredByPhone normaliza el teléfono', function () {
        $draft = $this->registrations->propose(E2E_A, ['workshop_name' => 'Taller A', 'city' => 'Cali', 'person_name' => 'Ana']);
        $store = $this->registrations->confirm(E2E_A, $draft['nonce'], 1, 'w')->store;
        Store::factory()->create(['status' => Store::STATUS_PENDING, 'review_decision' => null]); // del panel: sin solicitante

        expect(Store::awaitingReview()->count())->toBe(2)
            ->and(Store::awaitingReview()->registeredByPhone('+57 300 123 4567')->pluck('id')->all())->toBe([$store->id])
            ->and(Store::registeredByPhone(E2E_B)->exists())->toBeFalse();

        app(StoreAdminService::class)->approve($store, $this->admin);
        expect(Store::awaitingReview()->registeredByPhone(E2E_A)->exists())->toBeFalse()
            ->and(Store::registeredByPhone(E2E_A)->exists())->toBeTrue();
    });
});

describe('ciudad en Filament', function () {
    beforeEach(fn () => Filament::setCurrentPanel(Filament::getPanel('admin')));

    it('el usuario de taller la ve en solo lectura y no puede cambiarla manipulando la petición', function () {
        $store = Store::factory()->create(['city' => 'Cali']);
        $this->actingAs(User::factory()->create(['store_id' => $store->id, 'is_super_admin' => false]));

        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])
            ->assertSchemaStateSet(['city' => 'Cali'])
            ->assertFormFieldDisabled('city')
            ->set('data.city', 'Manipulada')
            ->call('save');

        expect($store->fresh()->city)->toBe('Cali');
    });

    it('el superadmin la edita', function () {
        $store = Store::factory()->create(['city' => 'Cali']);
        $this->actingAs($this->admin);

        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])
            ->assertFormFieldEnabled('city')
            ->fillForm(['city' => 'Palmira'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($store->fresh()->city)->toBe('Palmira');
    });
});
