<?php

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\AI\Tools\GuestTools;
use App\Services\AI\Tools\WorkshopTools;
use App\Services\Registration\RegistrationButtonHandler;
use App\Services\Registration\WorkshopRegistrationService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedAIProvider;

const GT_PHONE = '573001234567';
const GT_MECHANIC = '573101111111';

beforeEach(function () {
    Queue::fake();
    config(['ai.agent.primary.api_key' => 'sk-test', 'services.whatsapp.graph_version' => 'v20.0']);
    $this->metaOk = true;
    Http::fake(['graph.facebook.com/*' => fn () => $this->metaOk
        ? Http::response(['messages' => [['id' => 'wamid.out.' . uniqid('', true)]]])
        : Http::response(['error' => ['message' => 'boom']], 500)]);

    $this->args = ['workshop_name' => 'Taller El Pistón', 'city' => 'Cali', 'person_name' => 'Ana Gómez'];
    $this->registrations = app(WorkshopRegistrationService::class);
});

function gtScript(\App\Services\AI\Providers\AIResponse ...$responses): ScriptedAIProvider
{
    $provider = new ScriptedAIProvider('openai', ...$responses);
    app()->instance(AIProviderInterface::class, $provider);

    return $provider;
}

function gtPropose(array $args, string $reply = 'Revisa la vista previa y confirma.'): ScriptedAIProvider
{
    return gtScript(ScriptedAIProvider::tool(GuestTools::PROPOSE_REGISTRATION, $args), ScriptedAIProvider::text($reply));
}

function gtMessage(string $phone, string $body): void
{
    app()->call([new ProcessWhatsAppMessage($phone, $body, 'wamid.' . uniqid('', true), 'text'), 'handle']);
}

function gtPress(string $phone, string $replyId): void
{
    app()->call([new ProcessWhatsAppMessage($phone, null, 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

function gtSent(string $phone): Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === $phone)->map(fn ($p) => $p[0]->data())->values();
}

function gtPreviews(string $phone): Illuminate\Support\Collection
{
    return gtSent($phone)->filter(fn ($m) => ($m['type'] ?? null) === 'interactive'
        && str_starts_with($m['interactive']['action']['buttons'][0]['reply']['id'] ?? '', 'wsr:'))->values();
}

function gtButtonIds(array $preview): array
{
    return array_column(array_column($preview['interactive']['action']['buttons'], 'reply'), 'id');
}

function gtToolNames(ScriptedAIProvider $provider): array
{
    return array_column(array_column($provider->calls[0]['tools'], 'function'), 'name');
}

function gtToolResults(ScriptedAIProvider $provider): array
{
    return collect(end($provider->calls)['messages'])->where('role', 'tool')->map(fn ($m) => json_decode($m['content'], true))->values()->all();
}

describe('disponibilidad', function () {
    it('el invitado solo tiene proponer y reenviar su registro y ofrecer el registro como propietario, sin argumentos de teléfono ni permisos', function () {
        $provider = gtScript(ScriptedAIProvider::text('Hola'));

        gtMessage(GT_PHONE, 'hola');

        $definition = $provider->calls[0]['tools'][0]['function'];
        expect(gtToolNames($provider))->toBe([GuestTools::PROPOSE_REGISTRATION, GuestTools::SHOW_REGISTRATION, GuestTools::PROPOSE_OWNER_REGISTRATION])
            ->and((array) $provider->calls[0]['tools'][1]['function']['parameters']['properties'])->toBe([])
            ->and((array) $provider->calls[0]['tools'][2]['function']['parameters']['properties'])->toBe([])
            ->and(array_keys($definition['parameters']['properties']))->toBe(['workshop_name', 'city', 'person_name'])
            ->and($definition['parameters']['required'])->toBe(['workshop_name', 'city', 'person_name'])
            ->and($definition['parameters']['additionalProperties'])->toBeFalse();

        $system = $provider->calls[0]['messages'][0]['content'];
        expect($system)->toContain('### REGISTRO DE TALLERES')
            ->and($system)->toContain('No pidas el teléfono')
            ->and($system)->toContain('Nunca digas que el taller quedó registrado, aprobado o activo');
    });

    it('el contexto de taller no tiene la tool de registro', function () {
        $store = Store::factory()->subscribed()->create();
        StoreManager::create(['store_id' => $store->id, 'phone' => GT_MECHANIC, 'name' => 'Mecánico']);
        $provider = gtScript(ScriptedAIProvider::text('Hola'));

        gtMessage(GT_MECHANIC, 'hola');

        expect(gtToolNames($provider))->not->toContain(GuestTools::PROPOSE_REGISTRATION)
            ->and(gtToolNames($provider))->toContain(WorkshopTools::PROPOSE_WORK_ORDER)
            ->and($provider->calls[0]['messages'][0]['content'])->not->toContain('REGISTRO DE TALLERES');
    });

    it('el propietario registrado no tiene la tool de registro', function () {
        Contact::create(['phone' => GT_PHONE])->forceFill(['owner_registered_at' => now()])->save();
        $provider = gtScript(ScriptedAIProvider::text('Hola'));

        gtMessage(GT_PHONE, 'hola');

        expect(gtToolNames($provider))->not->toContain(GuestTools::PROPOSE_REGISTRATION);
    });
});

describe('propuesta y vista previa', function () {
    it('con los tres datos guarda el borrador y envía la vista previa con los tres botones; no registra', function () {
        $provider = gtPropose($this->args);

        gtMessage(GT_PHONE, 'Quiero registrar mi taller El Pistón en Cali, soy Ana Gómez');

        $draft = $this->registrations->draftFor(GT_PHONE);
        $preview = gtPreviews(GT_PHONE)->sole();
        $result = gtToolResults($provider)[0];

        expect($draft['data'])->toBe($this->args)
            ->and($result['ok'])->toBeTrue()
            ->and($result['data']['registered'])->toBeFalse()
            ->and($preview['interactive']['body']['text'])->toContain('Taller: Taller El Pistón')
            ->and($preview['interactive']['body']['text'])->toContain(WorkshopRegistrationService::DATA_NOTICE)
            ->and(gtButtonIds($preview))->toBe(array_keys($this->registrations->buttons($draft)))
            ->and(Store::count())->toBe(0)
            ->and(ContactConsent::count())->toBe(0);

        // La vista previa ES la respuesta: el texto de la IA no se envía (sin
        // segundo mensaje redundante). Todo queda en el historial de invitado.
        $guest = WhatsAppMessage::where('customer_phone', GT_PHONE)->orderBy('id')->get();
        expect($guest->pluck('context_key')->unique()->all())->toBe(['guest'])
            ->and($guest->pluck('role')->all())->toBe(['user', 'assistant'])
            ->and($guest[1]->content)->toBe($this->registrations->previewText($draft))
            ->and($guest[1]->content)->toContain(WorkshopRegistrationService::BUTTONS_HINT)
            ->and(gtSent(GT_PHONE))->toHaveCount(1);
    });

    it('el teléfono es siempre el del remitente: los argumentos de teléfono, estado o aprobación se descartan', function () {
        gtPropose([...$this->args, 'phone' => '573009999999', 'status' => 'active', 'review_decision' => 'approved', 'is_super_admin' => true]);

        gtMessage(GT_PHONE, 'registra mi taller');

        expect($this->registrations->draftFor(GT_PHONE)['data'])->toBe($this->args)
            ->and($this->registrations->draftFor('573009999999'))->toBeNull()
            ->and(gtPreviews('573009999999'))->toHaveCount(0);

        $draft = $this->registrations->draftFor(GT_PHONE);
        gtPress(GT_PHONE, "wsr:ok:{$draft['nonce']}:1");

        $store = Store::sole();
        expect($store->status)->toBe(Store::STATUS_PENDING)
            ->and($store->review_decision)->toBeNull()
            ->and($store->managers()->pluck('phone')->all())->toBe([GT_PHONE]);
    });

    it('sin la tool, un mensaje no crea borradores', function () {
        gtScript(ScriptedAIProvider::text('¿Cuál es el nombre de tu taller, la ciudad y tu nombre?'));

        gtMessage(GT_PHONE, 'quiero registrar mi taller');

        expect($this->registrations->draftFor(GT_PHONE))->toBeNull()
            ->and(gtPreviews(GT_PHONE))->toHaveCount(0);
    });

    it('si la vista previa no llega, un único aviso (en la respuesta) y no se registra nada', function () {
        gtPropose($this->args);
        $this->metaOk = false;

        gtMessage(GT_PHONE, 'registra mi taller');

        $assistant = WhatsAppMessage::where('customer_phone', GT_PHONE)->where('role', 'assistant')->orderBy('id')->get();
        $draft = $this->registrations->draftFor(GT_PHONE);
        expect($assistant)->toHaveCount(2)
            ->and($assistant[0]->content)->toBe($this->registrations->previewText($draft))
            ->and($assistant[0]->delivery_status)->toBe('failed')
            ->and($assistant[1]->content)->toContain(GuestTools::PREVIEW_FAILED_NOTICE)
            ->and($assistant->filter(fn ($m) => str_contains($m->content, RegistrationButtonHandler::PREVIEW_FAILED_NOTICE)))->toHaveCount(0)
            ->and(Store::count())->toBe(0);
    });

    it('dos propuestas en la misma respuesta: solo se envía la vista previa de la última', function () {
        gtScript(
            ScriptedAIProvider::tool(GuestTools::PROPOSE_REGISTRATION, $this->args, 'c1'),
            ScriptedAIProvider::tool(GuestTools::PROPOSE_REGISTRATION, [...$this->args, 'city' => 'Palmira'], 'c2'),
            ScriptedAIProvider::text('Revisa la vista previa.'),
        );

        gtMessage(GT_PHONE, 'registra mi taller');

        expect(gtPreviews(GT_PHONE)->sole()['interactive']['body']['text'])->toContain('Ciudad: Palmira');
    });
});

describe('corrección', function () {
    it('tras «Corregir», los nuevos datos generan otra vista previa que se confirma', function () {
        gtPropose($this->args);
        gtMessage(GT_PHONE, 'registra mi taller El Pistón en Cali, soy Ana Gómez');
        $first = $this->registrations->draftFor(GT_PHONE);

        gtPress(GT_PHONE, "wsr:edit:{$first['nonce']}:1");

        $provider = gtPropose([...$this->args, 'city' => 'Jamundí'], 'Te envío la nueva vista previa.');
        gtMessage(GT_PHONE, 'la ciudad es Jamundí');

        // El agente recibió el estado de corrección con los datos anteriores.
        expect($provider->calls[0]['messages'][0]['content'])->toContain('### REGISTRO EN CORRECCIÓN')
            ->and($provider->calls[0]['messages'][0]['content'])->toContain('ciudad «Cali»');

        $second = $this->registrations->draftFor(GT_PHONE);
        $previews = gtPreviews(GT_PHONE);
        expect($previews)->toHaveCount(2)
            ->and($previews[1]['interactive']['body']['text'])->toContain('Ciudad: Jamundí')
            ->and(gtButtonIds($previews[1]))->toBe(array_keys($this->registrations->buttons($second)))
            ->and($second['nonce'])->not->toBe($first['nonce']);

        // Los botones de la primera vista previa ya no registran; los de la nueva sí.
        gtPress(GT_PHONE, "wsr:ok:{$first['nonce']}:1");
        expect(Store::count())->toBe(0);

        gtPress(GT_PHONE, gtButtonIds($previews[1])[0]);
        expect(Store::sole()->city)->toBe('Jamundí');
    });

    it('con una propuesta sin confirmar el agente ve sus datos', function () {
        gtPropose($this->args);
        gtMessage(GT_PHONE, 'registra mi taller');

        $provider = gtScript(ScriptedAIProvider::text('Pulsa Confirmar en la vista previa.'));
        gtMessage(GT_PHONE, '¿y ahora?');

        expect($provider->calls[0]['messages'][0]['content'])->toContain('### PROPUESTA DE REGISTRO PENDIENTE')
            ->and($provider->calls[0]['messages'][0]['content'])->toContain('taller «Taller El Pistón»');
    });
});

describe('errores', function () {
    it('datos inválidos: devuelve el código y los campos, sin borrador ni vista previa', function () {
        $provider = gtPropose([...$this->args, 'city' => 'C'], '¿En qué ciudad está el taller?');

        gtMessage(GT_PHONE, 'registra mi taller');

        $result = gtToolResults($provider)[0];
        expect($result['ok'])->toBeFalse()
            ->and($result['error']['code'])->toBe('invalid_data')
            ->and($result['error']['details'])->toHaveKey('city')
            ->and($this->registrations->draftFor(GT_PHONE))->toBeNull()
            ->and(gtPreviews(GT_PHONE))->toHaveCount(0);
    });

    it('argumentos ilegibles o tool desconocida se rechazan', function () {
        $tools = new GuestTools(GT_PHONE, $this->registrations, app(RegistrationButtonHandler::class));

        expect($tools->execute(GuestTools::PROPOSE_REGISTRATION, '{no json')['error']['code'])->toBe('invalid_arguments')
            ->and($tools->execute('register_workshop', '{}')['error']['code'])->toBe('unknown_tool')
            ->and($tools->finish())->toBeNull()
            ->and($this->registrations->draftFor(GT_PHONE))->toBeNull();
    });

    it('solicitud pendiente de revisión: el agente lo sabe y la tool no inicia otra', function () {
        User::factory()->create(['is_super_admin' => true, 'whatsapp' => '573008880001']);
        $draft = $this->registrations->propose(GT_PHONE, $this->args);
        $this->registrations->confirm(GT_PHONE, $draft['nonce'], 1, 'wamid.c');

        $provider = gtPropose([...$this->args, 'workshop_name' => 'Otro taller'], 'Ya tienes una solicitud pendiente de revisión.');
        gtMessage(GT_PHONE, 'quiero registrar otro taller');

        $result = gtToolResults($provider)[0];
        expect($provider->calls[0]['messages'][0]['content'])->toContain('### SOLICITUD DE REGISTRO EN TRÁMITE')
            ->and($provider->calls[0]['messages'][0]['content'])->toContain('«Taller El Pistón»')
            ->and($result['error']['code'])->toBe('pending_exists')
            ->and(Store::count())->toBe(1)
            ->and($this->registrations->draftFor(GT_PHONE))->toBeNull()
            ->and(gtPreviews(GT_PHONE))->toHaveCount(0);
    });

    it('tras un rechazo puede volver a proponer', function () {
        $draft = $this->registrations->propose(GT_PHONE, $this->args);
        $store = $this->registrations->confirm(GT_PHONE, $draft['nonce'], 1, 'wamid.c')->store;
        app(App\Services\Admin\StoreAdminService::class)->reject($store, User::factory()->create(['is_super_admin' => true]), 'Datos incompletos');

        $provider = gtPropose($this->args);
        gtMessage(GT_PHONE, 'quiero registrar mi taller otra vez');

        expect($provider->calls[0]['messages'][0]['content'])->not->toContain('SOLICITUD DE REGISTRO EN TRÁMITE')
            ->and(gtToolResults($provider)[0]['ok'])->toBeTrue()
            ->and(gtPreviews(GT_PHONE))->toHaveCount(1);
    });
});
