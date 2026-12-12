<?php

use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\StoreManager;
use App\Models\User;
use App\Models\WhatsAppSession;
use App\Services\Identity\IdentityService;
use App\Services\Notifications\SuperAdminNotifier;
use App\Services\Registration\RegistrationException;
use App\Services\Registration\RegistrationResult;
use App\Services\Registration\WorkshopRegistrationService;
use App\Support\Phone;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

const REG_PHONE = '573001234567';

beforeEach(function () {
    Queue::fake();
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);
    $this->service = app(WorkshopRegistrationService::class);
    $this->input = ['workshop_name' => 'Taller El Pistón', 'city' => 'Cali', 'person_name' => 'Ana Gómez'];
});

function regException(callable $fn): RegistrationException
{
    try {
        $fn();
    } catch (RegistrationException $e) {
        return $e;
    }

    throw new RuntimeException('Se esperaba RegistrationException');
}

describe('propose()', function () {
    it('guarda el borrador con nonce, versión, estado y vencimiento de 30 minutos', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);

        expect($draft['nonce'])->toMatch('/^[a-f0-9]{32}$/')
            ->and($draft['version'])->toBe(1)
            ->and($draft['status'])->toBe(WorkshopRegistrationService::STATUS_PROPOSED)
            ->and($draft['data'])->toBe($this->input)
            ->and(Carbon\Carbon::parse($draft['expires_at'])->diffInMinutes(now(), true))->toEqualWithDelta(30, 0.1)
            ->and(WhatsAppSession::where('phone', REG_PHONE)->first()->registration_draft)->toBe($draft)
            ->and(Store::count())->toBe(0);
    });

    it('normaliza el teléfono del remitente', function () {
        $this->service->propose('+57 300 123 4567', $this->input);

        expect($this->service->draftFor(REG_PHONE))->not->toBeNull();
    });

    it('recorta espacios y quita caracteres de control', function () {
        $draft = $this->service->propose(REG_PHONE, [
            'workshop_name' => "  Taller\u{0000}  El\tPistón\u{200B} ",
            'city' => " Cali\n",
            'person_name' => 'Ana   Gómez',
        ]);

        expect($draft['data'])->toBe(['workshop_name' => 'Taller El Pistón', 'city' => 'Cali', 'person_name' => 'Ana Gómez']);
    });

    it('valida longitudes y campos faltantes', function (array $override, string $field) {
        $e = regException(fn () => $this->service->propose(REG_PHONE, [...$this->input, ...$override]));

        expect($e->errorCode)->toBe(RegistrationException::INVALID_DATA)
            ->and($e->errors)->toHaveKey($field)
            ->and(WhatsAppSession::where('phone', REG_PHONE)->value('registration_draft'))->toBeNull();
    })->with([
        'taller corto' => [['workshop_name' => 'AB'], 'workshop_name'],
        'taller largo' => [['workshop_name' => str_repeat('a', 101)], 'workshop_name'],
        'ciudad corta' => [['city' => 'C'], 'city'],
        'persona vacía' => [['person_name' => '   '], 'person_name'],
        'persona no texto' => [['person_name' => ['x']], 'person_name'],
        'solo controles' => [['city' => "\u{0001}\u{0002}"], 'city'],
    ]);

    it('ignora cualquier teléfono, estado o permiso incluido en los datos', function () {
        $draft = $this->service->propose(REG_PHONE, [...$this->input, 'phone' => '573009999999', 'status' => 'active', 'review_decision' => 'approved']);

        expect(array_keys($draft['data']))->toBe(['workshop_name', 'city', 'person_name']);

        $store = $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'wamid.c')->store;
        expect($store->status)->toBe(Store::STATUS_PENDING)
            ->and($store->review_decision)->toBeNull()
            ->and($store->managers()->pluck('phone')->all())->toBe([REG_PHONE]);
    });

    it('reemplaza la propuesta anterior no confirmada con un nonce nuevo', function () {
        $first = $this->service->propose(REG_PHONE, $this->input);
        $second = $this->service->propose(REG_PHONE, [...$this->input, 'city' => 'Palmira']);

        expect($second['nonce'])->not->toBe($first['nonce'])
            ->and($this->service->draftFor(REG_PHONE)['data']['city'])->toBe('Palmira');

        $e = regException(fn () => $this->service->confirm(REG_PHONE, $first['nonce'], 1, 'wamid.x'));
        expect($e->errorCode)->toBe(RegistrationException::NO_DRAFT)
            ->and(Store::count())->toBe(0);
    });

    it('rechaza una propuesta si el contacto ya tiene un taller pendiente de revisión', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);
        $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'wamid.1');

        $e = regException(fn () => $this->service->propose(REG_PHONE, [...$this->input, 'workshop_name' => 'Otro taller']));

        expect($e->errorCode)->toBe(RegistrationException::PENDING_EXISTS)
            ->and($this->service->draftFor(REG_PHONE))->toBeNull();
    });

    it('permite una nueva solicitud después de un rechazo', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);
        $store = $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'wamid.1')->store;
        app(App\Services\Admin\StoreAdminService::class)->reject($store, User::factory()->create(['is_super_admin' => true]), 'Datos incompletos');

        expect($this->service->propose(REG_PHONE, $this->input)['nonce'])->not->toBe($draft['nonce']);
    });

    it('no permite al número central de la plataforma', function () {
        $platform = Phone::platform();
        expect($platform)->toBe(Phone::normalize(TestCase::CENTRAL_DISPLAY_PHONE));

        $e = regException(fn () => $this->service->propose($platform, $this->input));

        expect($e->errorCode)->toBe(RegistrationException::PLATFORM_PHONE)
            ->and(WhatsAppSession::where('phone', $platform)->exists())->toBeFalse();
    });
});

describe('vista previa y botones', function () {
    it('genera el texto con los datos, el aviso de tratamiento de datos y los tres botones', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);

        $text = $this->service->previewText($draft);
        $buttons = $this->service->buttons($draft);

        expect($text)->toContain('Taller: Taller El Pistón')
            ->and($text)->toContain('Ciudad: Cali')
            ->and($text)->toContain('Responsable: Ana Gómez')
            ->and($text)->toContain(WorkshopRegistrationService::DATA_NOTICE)
            ->and(mb_strlen($text))->toBeLessThanOrEqual(App\Services\WhatsAppService::MAX_INTERACTIVE_BODY)
            ->and(array_values($buttons))->toBe(['Confirmar', 'Corregir', 'Cancelar'])
            ->and(array_keys($buttons))->toBe([
                "wsr:ok:{$draft['nonce']}:1", "wsr:edit:{$draft['nonce']}:1", "wsr:no:{$draft['nonce']}:1",
            ]);

        foreach (array_keys($buttons) as $id) {
            expect(WorkshopRegistrationService::parseButton($id))->toMatchArray(['nonce' => $draft['nonce'], 'version' => 1]);
        }
    });

    it('parseButton rechaza ids ajenos o mal formados', function (string $id) {
        expect(WorkshopRegistrationService::parseButton($id))->toBeNull();
    })->with(['wod:ok:1:1', 'wsr:ok:xyz:1', 'wsr:approve:' . str_repeat('a', 32) . ':1', 'wsr:ok:' . str_repeat('a', 32)]);
});

describe('vencimiento', function () {
    it('un borrador vencido no se confirma ni se corrige', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);
        $this->travel(31)->minutes();

        expect($this->service->draftFor(REG_PHONE))->toBeNull()
            ->and(regException(fn () => $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'w'))->errorCode)->toBe(RegistrationException::EXPIRED)
            ->and(regException(fn () => $this->service->startCorrection(REG_PHONE, $draft['nonce'], 1))->errorCode)->toBe(RegistrationException::EXPIRED)
            ->and(Store::count())->toBe(0);
    });

    it('antes de 30 minutos sigue vigente', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);
        $this->travel(29)->minutes();

        expect($this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'w')->code)->toBe(RegistrationResult::REGISTERED);
    });
});

describe('corrección y cancelación', function () {
    it('corregir invalida la versión vista y permite una nueva vista previa', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);

        $editing = $this->service->startCorrection(REG_PHONE, $draft['nonce'], 1);
        expect($editing['version'])->toBe(2)
            ->and($editing['status'])->toBe(WorkshopRegistrationService::STATUS_EDITING);

        // Repetir el botón no sube otra vez la versión.
        expect($this->service->startCorrection(REG_PHONE, $draft['nonce'], 1)['version'])->toBe(2);

        // Los botones de la versión 1 ya no confirman, y el borrador en edición tampoco.
        expect(regException(fn () => $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'w'))->errorCode)->toBe(RegistrationException::STALE)
            ->and(regException(fn () => $this->service->confirm(REG_PHONE, $draft['nonce'], 2, 'w'))->errorCode)->toBe(RegistrationException::STALE);

        $revised = $this->service->propose(REG_PHONE, [...$this->input, 'city' => 'Jamundí']);
        expect($this->service->previewText($revised))->toContain('Ciudad: Jamundí');

        $store = $this->service->confirm(REG_PHONE, $revised['nonce'], $revised['version'], 'w')->store;
        expect($store->city)->toBe('Jamundí');
    });

    it('corregir otra versión o un nonce ajeno se rechaza', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);

        expect(regException(fn () => $this->service->startCorrection(REG_PHONE, $draft['nonce'], 5))->errorCode)->toBe(RegistrationException::STALE)
            ->and(regException(fn () => $this->service->startCorrection(REG_PHONE, str_repeat('0', 32), 1))->errorCode)->toBe(RegistrationException::NO_DRAFT);
    });

    it('cancelar descarta el borrador y es idempotente', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);

        expect($this->service->cancel(REG_PHONE, str_repeat('0', 32)))->toBeFalse()
            ->and($this->service->draftFor(REG_PHONE))->not->toBeNull()
            ->and($this->service->cancel(REG_PHONE, $draft['nonce']))->toBeTrue()
            ->and($this->service->cancel(REG_PHONE, $draft['nonce']))->toBeFalse()
            ->and($this->service->draftFor(REG_PHONE))->toBeNull()
            ->and(regException(fn () => $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'w'))->errorCode)->toBe(RegistrationException::NO_DRAFT);
    });
});

describe('confirm()', function () {
    it('crea el taller pendiente con encargado, consentimiento y auditoría, y limpia el borrador', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);

        $result = $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'wamid.confirm');
        $store = $result->store->fresh();
        $contact = Contact::where('phone', REG_PHONE)->first();

        expect($result->code)->toBe(RegistrationResult::REGISTERED)
            ->and($store->name)->toBe('Taller El Pistón')
            ->and($store->city)->toBe('Cali')
            ->and($store->status)->toBe(Store::STATUS_PENDING)
            ->and($store->review_decision)->toBeNull()
            ->and($store->reviewed_at)->toBeNull()
            ->and($store->registration_reference)->toBe("wsr:{$draft['nonce']}")
            ->and($store->registered_by_contact_id)->toBe($contact->id)
            ->and($contact->name)->toBe('Ana Gómez')
            ->and($store->canOperateWorkshop())->toBeFalse();

        $manager = StoreManager::where('store_id', $store->id)->sole();
        expect($manager->phone)->toBe(REG_PHONE)
            ->and($manager->name)->toBe('Ana Gómez')
            ->and($manager->is_active)->toBeTrue();

        $consent = ContactConsent::where('contact_id', $contact->id)->sole();
        expect($consent->purpose)->toBe(ContactConsent::PURPOSE_DATA_PROCESSING)
            ->and($consent->granted)->toBeTrue()
            ->and($consent->source)->toBe(ContactConsent::SOURCE_WHATSAPP)
            ->and($consent->reference)->toBe('wamid.confirm');

        $event = StoreAuditEvent::where('store_id', $store->id)->sole();
        expect($event->action)->toBe(StoreAuditEvent::STORE_REGISTERED)
            ->and($event->source)->toBe(StoreAuditEvent::SOURCE_WHATSAPP_REGISTRATION)
            ->and($event->user_id)->toBeNull()
            ->and($event->after)->toBe(['name' => 'Taller El Pistón', 'city' => 'Cali', 'status' => 'pending']);

        expect(WhatsAppSession::where('phone', REG_PHONE)->value('registration_draft'))->toBeNull();
    });

    it('no da acceso de taller: el remitente sigue solo con el contexto de invitado', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);
        $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'w');

        $identity = app(IdentityService::class);
        expect(array_map(fn ($c) => $c->key(), $identity->availableContexts($identity->resolve(REG_PHONE))))->toBe(['guest']);
    });

    it('reutiliza el contacto existente y no cambia su nombre', function () {
        $contact = Contact::create(['phone' => REG_PHONE, 'name' => 'Ana María']);
        $draft = $this->service->propose(REG_PHONE, $this->input);

        $store = $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'w')->store;

        expect(Contact::where('phone', REG_PHONE)->count())->toBe(1)
            ->and($contact->fresh()->name)->toBe('Ana María')
            ->and($store->registered_by_contact_id)->toBe($contact->id);
    });

    it('es idempotente: repetir la confirmación no crea otro taller ni vuelve a notificar', function () {
        User::factory()->create(['is_super_admin' => true, 'whatsapp' => '573008880001']);
        $draft = $this->service->propose(REG_PHONE, $this->input);

        $first = $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'wamid.1');
        $again = $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'wamid.1');
        $other = $this->service->confirm(REG_PHONE, $draft['nonce'], 2, 'wamid.2');

        expect($again->code)->toBe(RegistrationResult::ALREADY_REGISTERED)
            ->and($again->store->id)->toBe($first->store->id)
            ->and($other->code)->toBe(RegistrationResult::ALREADY_REGISTERED)
            ->and(Store::count())->toBe(1)
            ->and(StoreManager::count())->toBe(1)
            ->and(ContactConsent::count())->toBe(1)
            ->and(StoreAuditEvent::count())->toBe(1);

        Http::assertSentCount(1);
    });

    it('otro teléfono no puede confirmar el borrador ajeno', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);

        $e = regException(fn () => $this->service->confirm('573007654321', $draft['nonce'], 1, 'w'));

        expect($e->errorCode)->toBe(RegistrationException::NO_DRAFT)
            ->and(Store::count())->toBe(0)
            ->and($this->service->draftFor(REG_PHONE))->not->toBeNull();
    });

    it('otro teléfono no recibe el taller ya creado con ese nonce', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);
        $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'w');

        expect(regException(fn () => $this->service->confirm('573007654321', $draft['nonce'], 1, 'w'))->errorCode)
            ->toBe(RegistrationException::NO_DRAFT);
    });

    it('el número central no puede confirmar', function () {
        expect(regException(fn () => $this->service->confirm(Phone::platform(), str_repeat('a', 32), 1, 'w'))->errorCode)
            ->toBe(RegistrationException::PLATFORM_PHONE);
    });

    it('si falla la transacción revierte todo y conserva el borrador para reintentar', function () {
        $draft = $this->service->propose(REG_PHONE, $this->input);

        $fail = true;
        StoreAuditEvent::creating(function () use (&$fail) {
            if ($fail) {
                throw new RuntimeException('fallo simulado');
            }
        });

        expect(fn () => $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'w'))->toThrow(RuntimeException::class, 'fallo simulado');

        expect(Store::count())->toBe(0)
            ->and(StoreManager::count())->toBe(0)
            ->and(ContactConsent::count())->toBe(0)
            ->and(Contact::where('phone', REG_PHONE)->value('name'))->toBeNull()
            ->and($this->service->draftFor(REG_PHONE))->toBe($draft);

        $fail = false;

        expect($this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'w')->code)->toBe(RegistrationResult::REGISTERED)
            ->and(Store::count())->toBe(1);
    });
});

describe('aviso a superadmins', function () {
    it('avisa después del commit a cada superadmin con WhatsApp', function () {
        User::factory()->create(['is_super_admin' => true, 'whatsapp' => '573008880001']);
        User::factory()->create(['is_super_admin' => false, 'whatsapp' => '573008880002']);
        $draft = $this->service->propose(REG_PHONE, $this->input);

        $this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'w');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['to'] === '573008880001'
            && str_contains($request['text']['body'], 'Nueva solicitud de registro de taller')
            && str_contains($request['text']['body'], 'Taller El Pistón')
            && str_contains($request['text']['body'], 'Cali'));
    });

    it('un fallo de la notificación no revierte ni invalida el registro', function () {
        Log::spy();
        $this->mock(SuperAdminNotifier::class)->shouldReceive('notify')->once()->andThrow(new RuntimeException('Meta caído'));
        $service = app(WorkshopRegistrationService::class);
        $draft = $service->propose(REG_PHONE, $this->input);

        $result = $service->confirm(REG_PHONE, $draft['nonce'], 1, 'w');

        expect($result->code)->toBe(RegistrationResult::REGISTERED)
            ->and($result->store->fresh()->status)->toBe(Store::STATUS_PENDING)
            ->and(StoreManager::count())->toBe(1)
            ->and(ContactConsent::count())->toBe(1)
            ->and($service->draftFor(REG_PHONE))->toBeNull();

        Log::shouldHaveReceived('warning')->with('REGISTRATION_NOTIFY_FAILED', Mockery::on(fn ($ctx) => $ctx['store_id'] === $result->store->id))->once();
    });

    it('un envío rechazado por Meta tampoco afecta el registro', function () {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'boom']], 500)]);
        User::factory()->create(['is_super_admin' => true, 'whatsapp' => '573008880001']);
        $draft = $this->service->propose(REG_PHONE, $this->input);

        expect($this->service->confirm(REG_PHONE, $draft['nonce'], 1, 'w')->code)->toBe(RegistrationResult::REGISTERED)
            ->and(Store::count())->toBe(1);
    });
});
