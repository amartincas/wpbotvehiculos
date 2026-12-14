<?php

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppPlatformSetting;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\AI\Tools\GuestTools;
use App\Services\Registration\RegistrationButtonHandler;
use App\Services\Registration\WorkshopRegistrationService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedAIProvider;

/*
| Conversación de registro observada en la prueba real (AMC Autos, Cali):
| vista previa + mensaje redundante de la IA, «Confirmar» escrito que
| reemplazaba la propuesta y una respuesta inventada de «solicitud pendiente».
*/

const RC_PHONE = '573001234567';

beforeEach(function () {
    Queue::fake();
    config(['ai.agent.primary.api_key' => 'sk-test', 'services.whatsapp.graph_version' => 'v20.0']);
    Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.out.' . uniqid('', true)]]])]);

    User::factory()->create(['is_super_admin' => true, 'whatsapp' => '573008880001']);
    $this->registrations = app(WorkshopRegistrationService::class);
    $this->data = ['workshop_name' => 'AMC Autos', 'city' => 'Cali', 'person_name' => 'Axel Martín'];
});

function rcAi(\App\Services\AI\Providers\AIResponse ...$responses): ScriptedAIProvider
{
    $provider = new ScriptedAIProvider('openai', ...$responses);
    app()->instance(AIProviderInterface::class, $provider);

    return $provider;
}

function rcSay(string $body): void
{
    app()->call([new ProcessWhatsAppMessage(RC_PHONE, $body, 'wamid.' . uniqid('', true), 'text'), 'handle']);
}

function rcPress(string $replyId): void
{
    app()->call([new ProcessWhatsAppMessage(RC_PHONE, null, 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

/** Mensajes salientes a RC_PHONE (cuerpos de texto o interactivos). */
function rcOutgoing(): Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === RC_PHONE)->map(fn ($p) => $p[0]->data())->values();
}

function rcPreviews(): Illuminate\Support\Collection
{
    return rcOutgoing()->filter(fn ($m) => str_starts_with($m['interactive']['action']['buttons'][0]['reply']['id'] ?? '', 'wsr:'))->values();
}

function rcButtons(array $preview): array
{
    return array_column(array_column($preview['interactive']['action']['buttons'], 'reply'), 'id');
}

it('reproduce la conversación real: una sola vista previa, «Confirmar» escrito no cambia nada y el botón registra un único taller', function () {
    // 1. Pide los datos.
    rcAi(ScriptedAIProvider::text('Claro, indícame el nombre del taller, la ciudad y el nombre del responsable.'));
    rcSay('Quiero registrar mi taller');

    // 2. Con los datos: SOLO la vista previa (el texto de la IA no se envía).
    rcAi(
        ScriptedAIProvider::tool(GuestTools::PROPOSE_REGISTRATION, $this->data),
        ScriptedAIProvider::text('He guardado la propuesta… selecciona Confirmar, Corregir o Cancelar. ¿Qué opción eliges?'),
    );
    $before = rcOutgoing()->count();
    rcSay('AMC Autos, Cali, Axel Martín');

    $sent = rcOutgoing()->slice($before)->values();
    $draft = $this->registrations->draftFor(RC_PHONE);
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['type'])->toBe('interactive')
        ->and($sent[0]['interactive']['body']['text'])->toContain(WorkshopRegistrationService::BUTTONS_HINT)
        ->and($sent[0]['interactive']['body']['text'])->not->toContain('¿Confirmas')
        ->and(WhatsAppMessage::where('content', 'like', 'He guardado%')->exists())->toBeFalse();
    $firstButtons = rcButtons($sent[0]);

    // 3. «Confirmar» ESCRITO: sin IA, sin taller, mismo borrador; se reenvía la
    //    MISMA vista previa (mismos botones) con la indicación, en un solo mensaje.
    $ai = rcAi(); // si se llamara a la IA, fallaría por falta de respuestas
    $before = rcOutgoing()->count();
    rcSay('Confirmar');

    $sent = rcOutgoing()->slice($before)->values();
    expect($ai->calls)->toBe([])
        ->and(Store::count())->toBe(0)
        ->and($this->registrations->draftFor(RC_PHONE))->toBe($draft)
        ->and($sent)->toHaveCount(1)
        ->and(rcButtons($sent[0]))->toBe($firstButtons)
        ->and($sent[0]['interactive']['body']['text'])->toStartWith(RegistrationButtonHandler::TYPED_CHOICE_LEAD);

    // 4. El botón de la PRIMERA vista previa sigue valiendo: un único taller pendiente.
    rcPress($firstButtons[0]);
    rcPress($firstButtons[0]); // repetición

    $store = Store::sole();
    expect($store->status)->toBe(Store::STATUS_PENDING)
        ->and($store->review_decision)->toBeNull()
        ->and($store->name)->toBe('AMC Autos')
        ->and($this->registrations->draftFor(RC_PHONE))->toBeNull();
});

it('«Confirmar», «sí» o «cancelar» escritos sin vista previa vigente pasan a la IA (no se intercepta)', function () {
    $ai = rcAi(ScriptedAIProvider::text('¿En qué te ayudo?'));

    rcSay('Confirmar');

    expect($ai->calls)->toHaveCount(1)
        ->and(RegistrationButtonHandler::isTypedChoice('¡Sí!'))->toBeTrue()
        ->and(RegistrationButtonHandler::isTypedChoice('CANCELAR registro'))->toBeTrue()
        ->and(RegistrationButtonHandler::isTypedChoice('confirmar el taller y otra cosa'))->toBeFalse();
});

it('en corrección, «Confirmar» escrito lo atiende la IA con el estado de corrección', function () {
    $draft = $this->registrations->propose(RC_PHONE, $this->data);
    $this->registrations->startCorrection(RC_PHONE, $draft['nonce'], 1);
    $ai = rcAi(ScriptedAIProvider::text('Primero envíame los datos corregidos.'));

    rcSay('confirmar');

    expect($ai->calls)->toHaveCount(1)
        ->and($ai->calls[0]['messages'][0]['content'])->toContain('### REGISTRO EN CORRECCIÓN')
        ->and(rcPreviews())->toHaveCount(0);
});

it('la IA vuelve a proponer los MISMOS datos: se conserva la propuesta (botones anteriores válidos) y se reenvía', function () {
    $draft = $this->registrations->propose(RC_PHONE, $this->data);
    $ai = rcAi(ScriptedAIProvider::tool(GuestTools::PROPOSE_REGISTRATION, $this->data), ScriptedAIProvider::text('Listo.'));

    rcSay('AMC Autos, Cali, Axel Martín');

    $result = json_decode(collect(end($ai->calls)['messages'])->where('role', 'tool')->first()['content'], true);
    expect($this->registrations->draftFor(RC_PHONE))->toBe($draft)
        ->and($result['data']['status'])->toBe('same_proposal_resent')
        ->and(rcButtons(rcPreviews()->sole()))->toBe(array_keys($this->registrations->buttons($draft)));
});

it('«ver mi solicitud»: la tool de solo lectura reenvía la vista previa vigente y no agrega texto de la IA', function () {
    $draft = $this->registrations->propose(RC_PHONE, $this->data);
    rcAi(ScriptedAIProvider::tool(GuestTools::SHOW_REGISTRATION), ScriptedAIProvider::text('Te la reenvié.'));

    rcSay('no me llegaron los botones, muéstrame mi solicitud');

    expect(rcOutgoing())->toHaveCount(1)
        ->and(rcButtons(rcPreviews()->sole()))->toBe(array_keys($this->registrations->buttons($draft)))
        ->and($this->registrations->draftFor(RC_PHONE))->toBe($draft);
});

it('«ver mi solicitud» sin propuesta vigente: la tool lo informa y la IA responde', function () {
    $ai = rcAi(ScriptedAIProvider::tool(GuestTools::SHOW_REGISTRATION), ScriptedAIProvider::text('No tienes una propuesta vigente.'));

    rcSay('muéstrame mi solicitud');

    $result = json_decode(collect(end($ai->calls)['messages'])->where('role', 'tool')->first()['content'], true);
    expect($result['error']['code'])->toBe('no_draft')
        ->and(rcOutgoing()->sole()['text']['body'])->toBe('No tienes una propuesta vigente.');
});

describe('instrucciones de pago tras confirmar', function () {
    it('configuradas en el panel: se envían tal cual con la petición del comprobante', function () {
        WhatsAppPlatformSetting::current()->update(['workshop_payment_instructions' => "Suscripción mensual.\nCuenta de ahorros 000-000 (ejemplo de prueba)."]);
        $draft = $this->registrations->propose(RC_PHONE, $this->data);

        rcPress(array_keys($this->registrations->buttons($draft))[0]);

        $reply = rcOutgoing()->last()['text']['body'];
        expect($reply)->toContain('Recibimos la solicitud de registro del taller «AMC Autos»')
            ->and($reply)->toContain("Cuenta de ahorros 000-000 (ejemplo de prueba).")
            ->and($reply)->toContain('envía por aquí la foto o el PDF del comprobante');
    });

    it('sin configurar: no menciona precios ni pide comprobante', function () {
        $draft = $this->registrations->propose(RC_PHONE, $this->data);

        rcPress(array_keys($this->registrations->buttons($draft))[0]);

        $reply = rcOutgoing()->last()['text']['body'];
        expect($reply)->toContain('El equipo de la plataforma te enviará por aquí las instrucciones de pago')
            ->and($reply)->not->toContain('comprobante');
    });

    it('la IA conoce las instrucciones configuradas cuando la solicitud está en trámite', function () {
        WhatsAppPlatformSetting::current()->update(['workshop_payment_instructions' => 'Pague en la cuenta indicada por el equipo.']);
        $draft = $this->registrations->propose(RC_PHONE, $this->data);
        $this->registrations->confirm(RC_PHONE, $draft['nonce'], 1, 'wamid.c');
        $ai = rcAi(ScriptedAIProvider::text('Estas son las instrucciones.'));

        rcSay('¿cómo pago?');

        expect($ai->calls[0]['messages'][0]['content'])->toContain('### SOLICITUD DE REGISTRO EN TRÁMITE')
            ->and($ai->calls[0]['messages'][0]['content'])->toContain('Pague en la cuenta indicada por el equipo.');
    });
});
