<?php

/*
 * Módulo del propietario: acceso, registro, vínculo de vehículos y
 * aislamiento. La IA está guionada: se verifica el backend, no la decisión
 * del modelo real.
 */

use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\OwnerActivityEvent;
use App\Models\OwnerDraft;
use App\Models\OwnerVehicle;
use App\Models\VehicleMaintenanceRecord;
use App\Services\AI\Tools\GuestTools;
use App\Services\AI\Tools\OwnerTools;
use App\Services\AI\Tools\WorkshopTools;
use App\Services\Identity\IdentityService;
use App\Services\Owner\OwnerAccess;
use App\Services\Owner\OwnerEntitlements;
use App\Services\Owner\OwnerException;
use App\Services\Owner\OwnerRegistrationService;

require_once __DIR__ . '/helpers.php';

const OA_OWNER = '573201110001';
const OA_OTHER = '573201110002';
const OA_STRANGER = '573201110003';

beforeEach(function () {
    ownFakeMeta();
    $this->mechanic = ownWorkshop('Taller Uno', '573101110001');
    $this->mechanicB = ownWorkshop('Taller Dos', '573101110002');
});

// ── 1. Propietario registrado en modo open ──────────────────────────────

it('1. open: el propietario registrado usa sus herramientas sin pago', function () {
    config(['owners.access_mode' => 'open']);
    $owner = ownRegister(OA_OWNER);
    ownOrder($this->mechanic, 'ABC123', OA_OWNER);
    ownLink($owner, 'ABC123');

    $provider = ownSay(OA_OWNER, '¿qué carros tengo?', [ownTool(OwnerTools::LIST_MY_VEHICLES), ownText('Tienes ABC123.')]);
    $result = ownResults($provider)[0];

    expect(app(OwnerAccess::class)->mode())->toBe('open')
        ->and(ownToolNames($provider))->toContain(OwnerTools::GET_MY_HISTORY, OwnerTools::PROPOSE_RECORD, OwnerTools::PROPOSE_REMINDER)
        ->and(ownToolNames($provider))->not->toContain(WorkshopTools::FIND_WORK_ORDERS)
        ->and($result['ok'])->toBeTrue()
        ->and($result['data']['vehicles'])->toBe([['plate' => 'ABC123', 'vehicle' => '']]);
});

// ── 2. No registrado ────────────────────────────────────────────────────

it('2. un número no registrado no tiene herramientas de propietario y el backend lo rechaza', function () {
    $provider = ownSay(OA_STRANGER, 'quiero ver mi historial', [ownText('Para eso debes registrarte.')]);

    expect(ownToolNames($provider))->toBe([GuestTools::PROPOSE_REGISTRATION, GuestTools::SHOW_REGISTRATION, GuestTools::PROPOSE_OWNER_REGISTRATION])
        ->and(fn () => app(OwnerAccess::class)->authorizePhone(OA_STRANGER))->toThrow(OwnerException::class, 'solo para propietarios registrados');
});

// ── 3. Receptor de un informe sin registro ──────────────────────────────

it('3. quien solo figura como cliente de una orden (receptor de informes) no adquiere acceso al historial', function () {
    ownOrder($this->mechanic, 'ABC123', OA_OWNER);
    $contact = Contact::where('phone', OA_OWNER)->sole();

    $provider = ownSay(OA_OWNER, '¿qué le hicieron a mi carro?', [ownText('Debes registrarte.')]);

    expect($contact->isRegisteredOwner())->toBeFalse()
        ->and(ownToolNames($provider))->not->toContain(OwnerTools::GET_MY_HISTORY)
        ->and(app(IdentityService::class)->availableContexts(app(IdentityService::class)->resolve(OA_OWNER))[0]->key())->toBe('guest')
        ->and(fn () => app(OwnerAccess::class)->authorize($contact))->toThrow(OwnerException::class);
});

// ── Registro con consentimiento ─────────────────────────────────────────

it('registro: el invitado recibe el consentimiento con botones; «Registrarme» guarda consentimiento y fecha, sin vincular vehículos', function () {
    ownOrder($this->mechanic, 'ABC123', OA_OWNER);

    ownSay(OA_OWNER, 'quiero registrarme como propietario', [ownTool(GuestTools::PROPOSE_OWNER_REGISTRATION), ownText('ignorado')]);

    expect(ownBody(ownLastSent(OA_OWNER)))->toContain('Al pulsar «Registrarme» autorizas')
        ->and(ownButtons(OA_OWNER))->toBe(['owr:yes:v1', 'owr:no'])
        ->and(Contact::where('phone', OA_OWNER)->sole()->isRegisteredOwner())->toBeFalse();

    ownPress(OA_OWNER, 'owr:yes:v1', 'wamid.reg-1');
    ownPress(OA_OWNER, 'owr:yes:v1', 'wamid.reg-2'); // segunda pulsación: idempotente

    $contact = Contact::where('phone', OA_OWNER)->sole();
    $consents = ContactConsent::where('contact_id', $contact->id)->where('purpose', ContactConsent::PURPOSE_DATA_PROCESSING)->get();

    expect($contact->isRegisteredOwner())->toBeTrue()
        ->and($consents)->toHaveCount(1)
        ->and($consents->first()->granted)->toBeTrue()
        ->and($consents->first()->reference)->toBe('owner_registration:v1:wamid.reg-1')
        ->and(OwnerVehicle::count())->toBe(0)
        ->and(ownBody(ownLastSent(OA_OWNER)))->toContain('Ya estabas registrado');

    // Registrado pero sin vínculo: no ve la orden en que fue cliente; solo se le sugiere la placa.
    $provider = ownSay(OA_OWNER, 'mi historial', [ownTool(OwnerTools::GET_MY_HISTORY), ownTool(OwnerTools::LIST_MY_VEHICLES, [], 'call_2'), ownText('ok')]);
    [$history, $vehicles] = ownResults($provider);

    expect($history['data']['count'])->toBe(0)
        ->and($vehicles['data'])->toBe(['vehicles' => [], 'suggested_plates' => ['ABC123']]);
});

it('registro: «Cancelar» no registra ni guarda consentimiento', function () {
    ownPress(OA_OWNER, 'owr:no');

    expect(Contact::where('phone', OA_OWNER)->first()?->isRegisteredOwner())->toBeFalsy()
        ->and(ContactConsent::count())->toBe(0);
});

// ── 4. Sin vínculo autorizado ───────────────────────────────────────────

it('4. conocer una placa no da acceso: sin vínculo no hay historial; con vínculo, solo sus órdenes como cliente', function () {
    $owner = ownRegister(OA_OWNER);
    ownOrder($this->mechanic, 'XYZ987', OA_OTHER);              // de otra persona
    $mine = ownOrder($this->mechanicB, 'XYZ987', OA_OWNER);     // suya

    $provider = ownSay(OA_OWNER, 'historial de XYZ987', [
        ownTool(OwnerTools::GET_MY_HISTORY, ['plate' => 'XYZ987']),
        ownTool(OwnerTools::PROPOSE_RECORD, ['plate' => 'XYZ987', 'event_type' => 'repair', 'event_date' => now()->format('Y-m-d'), 'description' => 'Frenos'], 'call_2'),
        ownText('ok'),
    ]);
    [$history, $record] = ownResults($provider);

    expect($history['error']['code'])->toBe('not_linked')
        ->and($history['error']['message'])->not->toContain('otro')
        ->and($record['error']['code'])->toBe('not_linked')
        ->and(OwnerDraft::count())->toBe(0);

    ownLink($owner, 'XYZ987');
    $provider = ownSay(OA_OWNER, 'historial de XYZ987', [ownTool(OwnerTools::GET_MY_HISTORY, ['plate' => 'XYZ987']), ownText('ok')]);
    $entries = ownResults($provider)[0]['data']['entries'];

    expect(array_column($entries, 'order_id'))->toBe([$mine->id]);
});

it('4b. vincular exige confirmar con botón; el vínculo no se crea solo por pedirlo', function () {
    $owner = ownRegister(OA_OWNER);

    ownSay(OA_OWNER, 'agrega mi carro JKL456', [ownTool(OwnerTools::PROPOSE_LINK, ['plate' => 'jkl-456']), ownText('ignorado')]);

    expect(OwnerVehicle::count())->toBe(0)
        ->and(ownBody(ownLastSent(OA_OWNER)))->toContain('Vincular el vehículo JKL456')->toContain('No da acceso a trabajos de otros clientes');

    ownPress(OA_OWNER, ownConfirmButton(OA_OWNER));

    expect(OwnerVehicle::active()->where('contact_id', $owner->id)->count())->toBe(1)
        ->and(OwnerActivityEvent::where('action', 'linked')->count())->toBe(1);
});

it('4c. el número escrito sin indicativo por el taller es el mismo propietario (identidad canónica de informes)', function () {
    $owner = ownRegister(OA_OWNER);
    $order = ownOrder($this->mechanic, 'ABC123', substr(OA_OWNER, 2)); // 3201110001
    ownLink($owner, 'ABC123');

    $provider = ownSay(OA_OWNER, 'historial', [ownTool(OwnerTools::GET_MY_HISTORY), ownText('ok')]);

    expect(array_column(ownResults($provider)[0]['data']['entries'], 'order_id'))->toBe([$order->id]);
});

// ── 5. Varios vehículos ─────────────────────────────────────────────────

it('5. con varios vehículos el historial general los incluye todos y por placa solo ese', function () {
    $owner = ownRegister(OA_OWNER);
    $a = ownOrder($this->mechanic, 'ABC123', OA_OWNER);
    $b = ownOrder($this->mechanicB, 'DEF456', OA_OWNER);
    ownLink($owner, 'ABC123');
    ownLink($owner, 'DEF456');

    $provider = ownSay(OA_OWNER, 'historial', [
        ownTool(OwnerTools::GET_MY_HISTORY),
        ownTool(OwnerTools::GET_MY_HISTORY, ['plate' => 'DEF456'], 'call_2'),
        ownText('ok'),
    ]);
    [$all, $one] = ownResults($provider);

    expect(array_column($all['data']['entries'], 'order_id'))->toEqualCanonicalizing([$a->id, $b->id])
        ->and(array_column($one['data']['entries'], 'order_id'))->toBe([$b->id])
        ->and($provider->calls[0]['messages'][0]['content'])->toContain('Vehículos vinculados ahora: ABC123, DEF456');
});

// ── 6. Aislamiento entre propietarios ───────────────────────────────────

it('6. un propietario no ve ni toca registros, recordatorios ni propuestas de otro, aunque vincule la misma placa', function () {
    $owner = ownRegister(OA_OWNER);
    $other = ownRegister(OA_OTHER);
    ownOrder($this->mechanic, 'ABC123', OA_OTHER);
    ownLink($owner, 'ABC123');
    ownLink($other, 'ABC123');

    ownSay(OA_OTHER, 'cambié la batería', [ownTool(OwnerTools::PROPOSE_RECORD, ['plate' => 'ABC123', 'event_type' => 'component_replacement', 'event_date' => now()->format('Y-m-d'), 'description' => 'Batería nueva']), ownText('x')]);
    $otherButton = ownConfirmButton(OA_OTHER);
    ownPress(OA_OTHER, $otherButton);
    $record = VehicleMaintenanceRecord::sole();

    // El dueño pulsa el botón ajeno: no alcanza la propuesta de otro número.
    ownPress(OA_OWNER, str_replace('own:ok:', 'own:no:', $otherButton));
    expect(ownBody(ownLastSent(OA_OWNER)))->toBe(\App\Services\Owner\OwnerDraftService::NOT_AVAILABLE);

    $provider = ownSay(OA_OWNER, 'historial', [
        ownTool(OwnerTools::GET_MY_HISTORY, ['plate' => 'ABC123']),
        ownTool(OwnerTools::PROPOSE_RECORD_DELETION, ['record_id' => $record->id], 'call_2'),
        ownText('ok'),
    ]);
    [$history, $delete] = ownResults($provider);

    expect($history['data']['count'])->toBe(0)                 // ni la orden del otro ni su registro
        ->and($delete['error']['code'])->toBe('not_found')
        ->and($record->fresh()->deleted_at)->toBeNull();
});

it('6b. vehículo vendido: el nuevo dueño no ve las órdenes del anterior ni el anterior las del nuevo', function () {
    $previous = ownRegister(OA_OTHER);
    $old = ownOrder($this->mechanic, 'ABC123', OA_OTHER);       // cuando era del anterior
    ownLink($previous, 'ABC123');
    $owner = ownRegister(OA_OWNER);
    $new = ownOrder($this->mechanicB, 'ABC123', OA_OWNER);      // ya del nuevo dueño
    ownLink($owner, 'ABC123');

    $mine = ownResults(ownSay(OA_OWNER, 'historial', [ownTool(OwnerTools::GET_MY_HISTORY, ['plate' => 'ABC123']), ownText('ok')]))[0]['data'];
    $theirs = ownResults(ownSay(OA_OTHER, 'historial', [ownTool(OwnerTools::GET_MY_HISTORY, ['plate' => 'ABC123']), ownText('ok')]))[0]['data'];

    expect(array_column($mine['entries'], 'order_id'))->toBe([$new->id])
        ->and(array_column($theirs['entries'], 'order_id'))->toBe([$old->id])
        ->and($mine['workshop_total_known'])->toEqual(100000);
});

// ── 7. Modo subscription ────────────────────────────────────────────────

it('7. subscription: sin suscripción verificable se deniega; con suscripción activa se permite; registrado no equivale a suscrito', function () {
    $owner = ownRegister(OA_OWNER);
    ownLink($owner, 'ABC123');
    config(['owners.access_mode' => 'subscription']);

    $provider = ownSay(OA_OWNER, 'mis carros', [ownTool(OwnerTools::LIST_MY_VEHICLES), ownText('ok')]);

    expect(ownResults($provider)[0]['error']['code'])->toBe(OwnerAccess::SUBSCRIPTION_REQUIRED)
        ->and($provider->calls[0]['messages'][0]['content'])->toContain('PROPIETARIO SIN ACCESO')->not->toContain('ABC123')
        ->and(fn () => app(OwnerAccess::class)->authorize($owner))->toThrow(OwnerException::class, 'suscripción activa');

    $entitled = new class implements OwnerEntitlements {
        public bool $active = true;

        public function hasActiveSubscription(Contact $owner): bool
        {
            return $this->active;
        }
    };
    app()->instance(OwnerEntitlements::class, $entitled);

    $provider = ownSay(OA_OWNER, 'mis carros', [ownTool(OwnerTools::LIST_MY_VEHICLES), ownText('ok')]);
    expect(ownResults($provider)[0]['ok'])->toBeTrue();

    $entitled->active = false;
    expect(fn () => app(OwnerAccess::class)->authorize($owner))->toThrow(OwnerException::class);
});

it('7b. un modo desconocido se trata como subscription (se deniega)', function () {
    $owner = ownRegister(OA_OWNER);
    config(['owners.access_mode' => 'gratis']);

    expect(app(OwnerAccess::class)->mode())->toBe('subscription')
        ->and(fn () => app(OwnerAccess::class)->authorize($owner))->toThrow(OwnerException::class);
});

it('7c. la autorización se evalúa en cada operación: retirar el registro bloquea los botones pendientes', function () {
    $owner = ownRegister(OA_OWNER);
    ownLink($owner, 'ABC123');
    ownSay(OA_OWNER, 'aceite', [ownTool(OwnerTools::PROPOSE_RECORD, ['plate' => 'ABC123', 'event_type' => 'maintenance', 'event_date' => now()->format('Y-m-d'), 'description' => 'Cambio de aceite']), ownText('x')]);
    $button = ownConfirmButton(OA_OWNER);

    $owner->forceFill(['owner_registered_at' => null])->save();
    ownPress(OA_OWNER, $button);

    expect(VehicleMaintenanceRecord::count())->toBe(0)
        ->and(ownBody(ownLastSent(OA_OWNER)))->toContain('solo para propietarios registrados');
});

// ── 17. Propietario y gestor de taller ──────────────────────────────────

it('17. un gestor puede registrarse como propietario por comando y luego usa cada perfil por separado', function () {
    $phone = $this->mechanic->phone;
    ownOrder($this->mechanic, 'ABC123', $phone);

    // Como gestor (único contexto): el comando envía el consentimiento, sin IA.
    $provider = ownSay($phone, 'Registrarme como propietario', [ownText('no debe usarse')]);
    expect($provider->calls)->toHaveCount(0)
        ->and(ownButtons($phone))->toBe(['owr:yes:v1', 'owr:no']);

    ownPress($phone, 'owr:yes:v1');
    $identity = app(IdentityService::class);
    $contexts = array_map(fn ($c) => $c->key(), $identity->availableContexts($identity->resolve($phone)));

    expect($contexts)->toContain("store:{$this->mechanic->store_id}", 'owner');

    // Perfil propietario: herramientas de propietario, ninguna de taller.
    ownPress($phone, 'ctx:owner');
    $owner = Contact::where('phone', $phone)->sole();
    ownLink($owner, 'ABC123');
    $provider = ownSay($phone, 'mi historial', [ownTool(OwnerTools::GET_MY_HISTORY), ownText('ok')]);

    expect(ownToolNames($provider))->toContain(OwnerTools::GET_MY_HISTORY)->not->toContain(WorkshopTools::FIND_WORK_ORDERS)
        ->and(ownResults($provider)[0]['data']['count'])->toBe(1);

    // Perfil taller: herramientas de taller, ninguna de propietario.
    ownPress($phone, "ctx:store:{$this->mechanic->store_id}");
    $provider = ownSay($phone, 'órdenes abiertas', [ownTool(WorkshopTools::FIND_WORK_ORDERS, ['status' => 'open']), ownText('ok')]);

    expect(ownToolNames($provider))->toContain(WorkshopTools::FIND_WORK_ORDERS)->not->toContain(OwnerTools::GET_MY_HISTORY);
});

it('el comando de registro no registra por sí solo y un registrado recibe aviso sin botones', function () {
    expect(OwnerRegistrationService::isCommand('  registrarme  como PROPIETARIO!'))->toBeTrue()
        ->and(OwnerRegistrationService::isCommand('quiero registrarme como propietario de un taller'))->toBeFalse();

    ownRegister(OA_OWNER);
    ownSay(OA_OWNER, 'registrarme como propietario', [ownText('x')]);

    expect(ownBody(ownLastSent(OA_OWNER)))->toContain('Ya estás registrado');
});
