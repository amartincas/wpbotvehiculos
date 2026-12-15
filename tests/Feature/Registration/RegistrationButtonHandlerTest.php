<?php

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\ContactConsent;
use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\StoreManager;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSession;
use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;
use App\Services\Admin\StoreAdminService;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\Registration\RegistrationButtonHandler;
use App\Services\Registration\WorkshopRegistrationService;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderDraftService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedAIProvider;

const RB_PHONE = '573001234567';
const RB_OTHER = '573007654321';
const RB_ADMIN = '573008880001';

beforeEach(function () {
    Queue::fake();
    config(['services.whatsapp.graph_version' => 'v20.0']);
    $this->metaOk = true;
    Http::fake(['graph.facebook.com/*' => fn () => $this->metaOk
        ? Http::response(['messages' => [['id' => 'wamid.out.' . uniqid('', true)]]])
        : Http::response(['error' => ['message' => 'boom']], 500)]);

    // La IA nunca debe intervenir en un botón de registro.
    $this->ai = new ScriptedAIProvider('openai');
    app()->instance(AIProviderInterface::class, $this->ai);

    $this->admin = User::factory()->create(['is_super_admin' => true, 'whatsapp' => RB_ADMIN]);
    $this->service = app(WorkshopRegistrationService::class);
    $this->input = ['workshop_name' => 'Taller El Pistón', 'city' => 'Cali', 'person_name' => 'Ana Gómez'];
});

function rbPress(string $phone, string $replyId, ?string $wamid = null): void
{
    app()->call([new ProcessWhatsAppMessage($phone, null, $wamid ?? 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

function rbSent(string $phone): Illuminate\Support\Collection
{
    return Http::recorded(fn (HttpRequest $r) => ($r->data()['to'] ?? null) === $phone)->map(fn ($p) => $p[0]->data())->values();
}

function rbTexts(string $phone): array
{
    return rbSent($phone)->where('type', 'text')->pluck('text.body')->values()->all();
}

function rbPreviews(string $phone): Illuminate\Support\Collection
{
    return rbSent($phone)->where('type', 'interactive')->values();
}

function rbId(array $draft, string $action, ?int $version = null): string
{
    return "wsr:{$action}:{$draft['nonce']}:" . ($version ?? $draft['version']);
}

describe('Confirmar', function () {
    it('registra el taller pendiente, responde, avisa una vez a los superadmins y guarda el historial de invitado', function () {
        $draft = $this->service->propose(RB_PHONE, $this->input);

        rbPress(RB_PHONE, rbId($draft, 'ok'), 'wamid.press.1');

        $store = Store::sole();
        expect($store->status)->toBe(Store::STATUS_PENDING)
            ->and($store->review_decision)->toBeNull()
            ->and(ContactConsent::sole()->reference)->toBe('wamid.press.1')
            ->and(rbTexts(RB_PHONE))->toHaveCount(1)
            ->and(rbTexts(RB_PHONE)[0])->toContain('Recibimos la solicitud de registro del taller «Taller El Pistón» (Cali)')
            ->and(rbTexts(RB_PHONE)[0])->toContain('pendiente de revisión')
            ->and(rbTexts(RB_ADMIN))->toHaveCount(1)
            ->and($this->ai->calls)->toBe([]);

        $history = WhatsAppMessage::where('customer_phone', RB_PHONE)->orderBy('id')->get();
        expect($history->pluck('context_key')->unique()->all())->toBe(['guest'])
            ->and($history->pluck('role')->all())->toBe(['user', 'assistant'])
            ->and($history[0]->content)->toBe('[Botón] Confirmar registro');
    });

    it('botón repetido tras confirmar: responde que ya fue registrado, sin duplicar ni volver a avisar', function () {
        $draft = $this->service->propose(RB_PHONE, $this->input);

        rbPress(RB_PHONE, rbId($draft, 'ok'));
        rbPress(RB_PHONE, rbId($draft, 'ok'));
        rbPress(RB_PHONE, rbId($draft, 'edit'));
        rbPress(RB_PHONE, rbId($draft, 'no'));

        $texts = rbTexts(RB_PHONE);
        expect(Store::count())->toBe(1)
            ->and(StoreManager::count())->toBe(1)
            ->and(ContactConsent::count())->toBe(1)
            ->and(StoreAuditEvent::count())->toBe(1)
            ->and(rbTexts(RB_ADMIN))->toHaveCount(1)
            ->and(array_slice($texts, 1))->each->toContain('ya fue registrada y está pendiente de revisión. No se creó otra.');
    });

    it('registro ya revisado y rechazado: lo informa y no crea otro', function () {
        $draft = $this->service->propose(RB_PHONE, $this->input);
        rbPress(RB_PHONE, rbId($draft, 'ok'));
        app(StoreAdminService::class)->reject(Store::sole(), $this->admin, 'Datos incompletos');

        rbPress(RB_PHONE, rbId($draft, 'ok'));

        expect(Store::count())->toBe(1)
            ->and(collect(rbTexts(RB_PHONE))->last())->toContain('ya fue revisada y no fue aprobada')
            ->and(rbTexts(RB_ADMIN))->toHaveCount(1);
    });

    it('registro ya revisado y aprobado: lo informa', function () {
        $draft = $this->service->propose(RB_PHONE, $this->input);
        rbPress(RB_PHONE, rbId($draft, 'ok'));
        app(StoreAdminService::class)->approve(Store::sole(), $this->admin);

        rbPress(RB_PHONE, rbId($draft, 'ok'));

        expect(Store::count())->toBe(1)
            ->and(collect(rbTexts(RB_PHONE))->last())->toContain('ya fue revisada y aprobada');
    });
});

describe('Corregir', function () {
    it('invalida la versión vista e indica cómo enviar los datos corregidos', function () {
        $draft = $this->service->propose(RB_PHONE, $this->input);

        rbPress(RB_PHONE, rbId($draft, 'edit'));

        expect($this->service->draftFor(RB_PHONE))->toMatchArray(['version' => 2, 'status' => WorkshopRegistrationService::STATUS_EDITING])
            ->and(rbTexts(RB_PHONE)[0])->toContain('Escríbeme los datos corregidos')
            ->and($this->ai->calls)->toBe([]);

        // El «Confirmar» de la versión vista ya no registra.
        rbPress(RB_PHONE, rbId($draft, 'ok', 1));

        expect(Store::count())->toBe(0)
            ->and(collect(rbTexts(RB_PHONE))->last())->toBe('Esa vista previa ya no es la vigente.')
            ->and(rbPreviews(RB_PHONE))->toHaveCount(0);
    });

    it('tras corregir, la nueva propuesta se confirma con su propia versión', function () {
        $draft = $this->service->propose(RB_PHONE, $this->input);
        rbPress(RB_PHONE, rbId($draft, 'edit'));

        $revised = $this->service->propose(RB_PHONE, [...$this->input, 'city' => 'Jamundí']);
        rbPress(RB_PHONE, rbId($revised, 'ok'));

        expect(Store::sole()->city)->toBe('Jamundí');
    });
});

describe('Cancelar', function () {
    it('descarta el borrador y lo confirma; repetir no crea nada', function () {
        $draft = $this->service->propose(RB_PHONE, $this->input);

        rbPress(RB_PHONE, rbId($draft, 'no'));
        rbPress(RB_PHONE, rbId($draft, 'no'));
        rbPress(RB_PHONE, rbId($draft, 'ok'));

        expect($this->service->draftFor(RB_PHONE))->toBeNull()
            ->and(Store::count())->toBe(0)
            ->and(rbTexts(RB_PHONE))->toBe([
                'Registro cancelado. No se creó ningún taller.',
                'Esa propuesta de registro ya no estaba activa. No se creó ningún taller.',
                RegistrationButtonHandler::NOT_AVAILABLE,
            ]);
    });
});

describe('borrador inválido', function () {
    it('versión inválida: responde y reenvía la vista previa vigente', function () {
        $draft = $this->service->propose(RB_PHONE, $this->input);

        rbPress(RB_PHONE, rbId($draft, 'ok', 7));

        $preview = rbPreviews(RB_PHONE)->sole();
        expect(Store::count())->toBe(0)
            ->and(rbTexts(RB_PHONE))->toBe(['Esa vista previa ya no es la vigente.'])
            ->and($preview['interactive']['body']['text'])->toContain('Taller: Taller El Pistón')
            ->and(array_column(array_column($preview['interactive']['action']['buttons'], 'reply'), 'id'))
            ->toBe(array_keys($this->service->buttons($draft)));
    });

    it('nonce reemplazado por una propuesta nueva: no registra y reenvía la vigente', function () {
        $old = $this->service->propose(RB_PHONE, $this->input);
        $current = $this->service->propose(RB_PHONE, [...$this->input, 'city' => 'Palmira']);

        rbPress(RB_PHONE, rbId($old, 'ok'));

        expect(Store::count())->toBe(0)
            ->and(rbTexts(RB_PHONE))->toBe([RegistrationButtonHandler::NOT_AVAILABLE])
            ->and(rbPreviews(RB_PHONE)->sole()['interactive']['body']['text'])->toContain('Ciudad: Palmira')
            ->and($this->service->draftFor(RB_PHONE)['nonce'])->toBe($current['nonce']);
    });

    it('nonce de otro teléfono: no toca el borrador ajeno ni le muestra sus datos', function () {
        $foreign = $this->service->propose(RB_OTHER, $this->input);

        rbPress(RB_PHONE, rbId($foreign, 'ok'));
        rbPress(RB_PHONE, rbId($foreign, 'edit'));
        rbPress(RB_PHONE, rbId($foreign, 'no'));

        expect(Store::count())->toBe(0)
            ->and($this->service->draftFor(RB_OTHER))->toBe($foreign)
            ->and(rbPreviews(RB_PHONE))->toHaveCount(0)
            ->and(rbSent(RB_OTHER))->toHaveCount(0)
            ->and(rbTexts(RB_PHONE))->toBe([
                RegistrationButtonHandler::NOT_AVAILABLE,
                RegistrationButtonHandler::NOT_AVAILABLE,
                'Esa propuesta de registro ya no estaba activa. No se creó ningún taller.',
            ]);
    });

    it('taller confirmado por otro teléfono: el nonce no revela nada', function () {
        $foreign = $this->service->propose(RB_OTHER, $this->input);
        rbPress(RB_OTHER, rbId($foreign, 'ok'));

        rbPress(RB_PHONE, rbId($foreign, 'ok'));
        rbPress(RB_PHONE, rbId($foreign, 'edit'));

        expect(Store::count())->toBe(1)
            ->and(rbTexts(RB_PHONE))->toBe([RegistrationButtonHandler::NOT_AVAILABLE, RegistrationButtonHandler::NOT_AVAILABLE]);
    });

    it('borrador vencido: lo informa y no registra', function () {
        $draft = $this->service->propose(RB_PHONE, $this->input);
        $this->travel(31)->minutes();

        rbPress(RB_PHONE, rbId($draft, 'ok'));

        expect(Store::count())->toBe(0)
            ->and(rbTexts(RB_PHONE))->toBe(['La propuesta de registro venció (30 minutos). Escríbeme de nuevo los datos del taller para generar una nueva.'])
            ->and(rbPreviews(RB_PHONE))->toHaveCount(0);
    });

    it('sin sesión: responde que no está disponible y no crea registros', function () {
        rbPress(RB_PHONE, 'wsr:ok:' . str_repeat('a', 32) . ':1');

        expect(Store::count())->toBe(0)
            ->and(ContactConsent::count())->toBe(0)
            ->and(rbTexts(RB_PHONE))->toBe([RegistrationButtonHandler::NOT_AVAILABLE])
            ->and(WhatsAppSession::where('phone', RB_PHONE)->value('registration_draft'))->toBeNull()
            ->and($this->ai->calls)->toBe([]);
    });

    it('id mal formado: responde que no está disponible, sin IA', function () {
        rbPress(RB_PHONE, 'wsr:approve:123');

        expect(rbTexts(RB_PHONE))->toBe([RegistrationButtonHandler::NOT_AVAILABLE])
            ->and(WhatsAppMessage::where('customer_phone', RB_PHONE)->where('role', 'user')->value('content'))->toBe('[Botón] Registro (opción no válida)')
            ->and($this->ai->calls)->toBe([]);
    });

    it('el Confirmar de una propuesta reemplazada, tras registrar la nueva, no crea un segundo taller', function () {
        $draft = $this->service->propose(RB_PHONE, $this->input);
        $other = $this->service->propose(RB_PHONE, [...$this->input, 'workshop_name' => 'Primero']);
        rbPress(RB_PHONE, rbId($other, 'ok'));

        rbPress(RB_PHONE, rbId($draft, 'ok'));

        expect(Store::count())->toBe(1)
            ->and(collect(rbTexts(RB_PHONE))->last())->toBe(RegistrationButtonHandler::NOT_AVAILABLE);
    });
});

describe('vista previa', function () {
    it('sendPreview envía los tres botones y guarda el texto en el historial de invitado', function () {
        $draft = $this->service->propose(RB_PHONE, $this->input);

        expect(app(RegistrationButtonHandler::class)->sendPreview($draft, RB_PHONE))->toBeTrue();

        $message = WhatsAppMessage::where('customer_phone', RB_PHONE)->sole();
        expect($message->context_key)->toBe('guest')
            ->and($message->role)->toBe('assistant')
            ->and($message->content)->toBe($this->service->previewText($draft))
            ->and(rbPreviews(RB_PHONE))->toHaveCount(1);
    });

    it('si Meta rechaza la vista previa la marca como fallida y no avisa por su cuenta (avisa quien llama)', function () {
        $draft = $this->service->propose(RB_PHONE, $this->input);
        $this->metaOk = false;

        expect(app(RegistrationButtonHandler::class)->sendPreview($draft, RB_PHONE))->toBeFalse()
            ->and(WhatsAppMessage::where('customer_phone', RB_PHONE)->sole()->delivery_status)->toBe('failed')
            ->and(rbTexts(RB_PHONE))->toBe([]);
    });

    it('reenvío fallido tras un botón viejo: un único aviso de fallo', function () {
        $draft = $this->service->propose(RB_PHONE, $this->input);
        $this->metaOk = false;

        rbPress(RB_PHONE, rbId($draft, 'ok', 7));

        $assistant = WhatsAppMessage::where('customer_phone', RB_PHONE)->where('role', 'assistant')->orderBy('id')->pluck('content')->all();
        expect($assistant)->toBe([
            'Esa vista previa ya no es la vigente.',
            $this->service->previewText($draft),
            RegistrationButtonHandler::PREVIEW_FAILED_NOTICE,
        ])->and(Store::count())->toBe(0);
    });
});

describe('enrutamiento', function () {
    it('handles() solo reconoce el prefijo wsr:', function () {
        expect(RegistrationButtonHandler::handles('wsr:ok:x:1'))->toBeTrue()
            ->and(RegistrationButtonHandler::handles('wod:ok:1:1'))->toBeFalse()
            ->and(RegistrationButtonHandler::handles('woa:yes:1:573001112233'))->toBeFalse()
            ->and(RegistrationButtonHandler::handles(null))->toBeFalse();
    });

    it('wod: y woa: siguen yendo al handler del taller, no al de registro', function () {
        $store = Store::factory()->subscribed()->create();
        $manager = StoreManager::create(['store_id' => $store->id, 'phone' => RB_OTHER, 'name' => 'Mecánico']);
        $drafts = app(WorkOrderDraftService::class);
        $proposal = $drafts->propose(WorkOrderActor::whatsapp($manager->load('store'), 'wamid.p'), [
            'plate' => 'ABC123', 'service_date' => storeToday($store)->toDateString(), 'services' => [['description' => 'Cambio de aceite', 'cost' => 50000]],
        ]);

        rbPress(RB_OTHER, "wod:ok:{$proposal->draft->id}:{$proposal->draft->version}");
        $order = WorkOrder::withoutGlobalScope('store')->sole();
        rbPress(RB_OTHER, "woa:no:{$order->id}:573001112233");

        expect(WorkOrderDraft::withoutGlobalScope('store')->sole()->status)->toBe(WorkOrderDraft::APPROVED)
            ->and(collect(rbTexts(RB_OTHER))->last())->toContain("el informe de la orden #{$order->id} no se enviará")
            ->and(WhatsAppMessage::where('customer_phone', RB_OTHER)->where('context_key', 'guest')->exists())->toBeFalse()
            ->and($this->ai->calls)->toBe([]);
    });
});
