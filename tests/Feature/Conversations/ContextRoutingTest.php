<?php

/*
 * Enrutamiento por contexto en el job: un contexto → se usa; varios → menú
 * interactivo, el mensaje queda en espera y se procesa tras una selección
 * validada en backend. La IA no decide el contexto.
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Conversation;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSession;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\Conversations\ContextResolver;
use App\Services\Conversations\ConversationContext;
use App\Services\Identity\IdentityService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScriptedAIProvider;

beforeEach(function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);

    $this->phone = '573001112233';
    $this->provider = new ScriptedAIProvider('openai', ...array_map(fn (int $i) => ScriptedAIProvider::text("Respuesta {$i}"), range(1, 10)));
    app()->instance(AIProviderInterface::class, $this->provider);

    $this->storeA = Store::factory()->subscribed()->create(['name' => 'Taller A', 'system_prompt' => 'Instrucciones de A']);
    $this->storeB = Store::factory()->subscribed()->create(['name' => 'Taller B', 'system_prompt' => 'Instrucciones de B']);
});

function inbound(string $phone, ?string $body, ?string $replyId = null): void
{
    $type = $replyId ? 'interactive' : 'text';
    app()->call([new ProcessWhatsAppMessage($phone, $body, 'wamid.' . uniqid('', true), $type, null, $replyId), 'handle']);
}

/** @return list<array> payloads enviados a Meta */
function sentPayloads(): array
{
    return Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages'))
        ->map(fn ($pair) => $pair[0]->data())
        ->values()
        ->all();
}

function lastMenuIds(): array
{
    $menu = collect(sentPayloads())->last(fn (array $p) => ($p['type'] ?? null) === 'interactive');

    return $menu['interactive']['type'] === 'button'
        ? array_map(fn ($b) => $b['reply']['id'], $menu['interactive']['action']['buttons'])
        : array_map(fn ($r) => $r['id'], $menu['interactive']['action']['sections'][0]['rows']);
}

function makeMember(Store $store, string $phone): void
{
    StoreManager::create(['store_id' => $store->id, 'phone' => $phone, 'name' => 'Personal']);
}

it('un contacto sin registro inicia una conversación en el contexto guest, sin menú', function () {
    inbound($this->phone, 'hola, ¿qué es esto?');

    expect(Conversation::where('customer_phone', $this->phone)->pluck('context_key')->all())->toBe(['guest'])
        ->and(Conversation::first()->store_id)->toBeNull()
        ->and(WhatsAppMessage::where('context_key', 'guest')->pluck('content')->all())->toBe(['hola, ¿qué es esto?', 'Respuesta 1'])
        ->and(collect(sentPayloads())->where('type', 'interactive'))->toHaveCount(0)
        ->and($this->provider->calls[0]['messages'][0]['content'])->not->toContain('Instrucciones de A');
});

it('con un solo contexto se usa directamente (personal de un taller)', function () {
    makeMember($this->storeA, $this->phone);

    inbound($this->phone, 'hola');

    expect(Conversation::pluck('context_key')->all())->toBe(["store:{$this->storeA->id}"])
        ->and($this->provider->calls[0]['messages'][0]['content'])->toContain('Instrucciones de A');
});

it('con varios contextos pide selección, guarda el mensaje y lo procesa tras elegir', function () {
    makeMember($this->storeA, $this->phone);
    app(IdentityService::class)->registerOwner($this->phone);

    inbound($this->phone, '¿cuándo me toca el cambio de aceite?');

    // Menú con botones (2 opciones), sin conversación ni respuesta de la IA aún.
    expect(lastMenuIds())->toBe(["ctx:store:{$this->storeA->id}", 'ctx:owner'])
        ->and($this->provider->calls)->toHaveCount(0)
        ->and(Conversation::count())->toBe(0)
        ->and(WhatsAppSession::where('phone', $this->phone)->first()->pending_messages)->toHaveCount(1);

    inbound($this->phone, 'Mis vehículos', 'ctx:owner');

    expect(Conversation::pluck('context_key')->all())->toBe(['owner'])
        ->and(WhatsAppMessage::where('context_key', 'owner')->pluck('content')->all())
        ->toBe(['¿cuándo me toca el cambio de aceite?', 'Respuesta 1'])
        ->and(WhatsAppSession::where('phone', $this->phone)->first()->pending_messages)->toBeNull()
        ->and($this->provider->calls[0]['messages'][1]['content'])->toBe('¿cuándo me toca el cambio de aceite?');

    // El siguiente mensaje sigue en el contexto activo sin volver a preguntar.
    inbound($this->phone, 'gracias');

    expect(WhatsAppMessage::where('context_key', 'owner')->count())->toBe(4)
        ->and(collect(sentPayloads())->where('type', 'interactive'))->toHaveCount(1);
});

it('el mismo teléfono mantiene historiales separados por contexto', function () {
    makeMember($this->storeA, $this->phone);
    makeMember($this->storeB, $this->phone);

    inbound($this->phone, 'mensaje para A');
    inbound($this->phone, 'Taller A', "ctx:store:{$this->storeA->id}");
    inbound($this->phone, 'CAMBIAR');
    inbound($this->phone, 'Taller B', "ctx:store:{$this->storeB->id}");
    inbound($this->phone, 'mensaje para B');

    expect(Conversation::where('customer_phone', $this->phone)->orderBy('context_key')->pluck('context_key')->all())
        ->toBe(["store:{$this->storeA->id}", "store:{$this->storeB->id}"])
        ->and(WhatsAppMessage::where('context_key', "store:{$this->storeA->id}")->where('role', 'user')->pluck('content')->all())->toBe(['mensaje para A'])
        ->and(WhatsAppMessage::where('context_key', "store:{$this->storeB->id}")->where('role', 'user')->pluck('content')->all())->toBe(['mensaje para B']);

    // La IA de B no recibió nada del historial de A.
    $lastCall = end($this->provider->calls)['messages'];
    expect(json_encode($lastCall, JSON_UNESCAPED_UNICODE))->not->toContain('mensaje para A')
        ->and($lastCall[0]['content'])->toContain('Instrucciones de B');
});

it('una selección manipulada hacia un taller ajeno se rechaza y no crea nada en él', function () {
    makeMember($this->storeA, $this->phone);
    app(IdentityService::class)->registerOwner($this->phone);
    $foreign = Store::factory()->subscribed()->create(['name' => 'Ajeno']);

    inbound($this->phone, 'hola');
    inbound($this->phone, 'Ajeno', "ctx:store:{$foreign->id}");

    expect(Conversation::where('store_id', $foreign->id)->exists())->toBeFalse()
        ->and(WhatsAppMessage::where('store_id', $foreign->id)->exists())->toBeFalse()
        ->and($this->provider->calls)->toHaveCount(0)
        // Se reenvía el menú (solo con sus opciones) avisando que la opción no está disponible.
        ->and(lastMenuIds())->toBe(["ctx:store:{$this->storeA->id}", 'ctx:owner'])
        ->and(collect(sentPayloads())->last()['interactive']['body']['text'])->toContain('no está disponible')
        // El mensaje en espera se conserva para cuando elija una opción válida.
        ->and(WhatsAppSession::where('phone', $this->phone)->first()->pending_messages)->toHaveCount(1);
});

it('un contacto sin rol no puede seleccionar el contexto de un taller ni el de propietario', function () {
    inbound($this->phone, 'Taller A', "ctx:store:{$this->storeA->id}");
    inbound($this->phone, 'Mis vehículos', 'ctx:owner');

    expect(Conversation::whereIn('context_key', ["store:{$this->storeA->id}", 'owner'])->exists())->toBeFalse()
        ->and($this->provider->calls)->toHaveCount(0);
});

it('un contexto activo que deja de estar permitido no se sigue usando', function () {
    makeMember($this->storeA, $this->phone);
    app(IdentityService::class)->registerOwner($this->phone);

    inbound($this->phone, 'Taller A', "ctx:store:{$this->storeA->id}");
    StoreManager::where('store_id', $this->storeA->id)->update(['is_active' => false]);

    inbound($this->phone, 'otro mensaje');

    // Solo queda el contexto de propietario: se usa directamente.
    expect(WhatsAppMessage::where('context_key', 'owner')->where('role', 'user')->pluck('content')->all())->toBe(['otro mensaje'])
        ->and(WhatsAppMessage::where('context_key', "store:{$this->storeA->id}")->where('content', 'otro mensaje')->exists())->toBeFalse();
});

it('el contexto activo vence tras el TTL y se vuelve a preguntar', function () {
    config(['services.whatsapp.context_ttl_minutes' => 60]);
    makeMember($this->storeA, $this->phone);
    makeMember($this->storeB, $this->phone);

    inbound($this->phone, 'Taller A', "ctx:store:{$this->storeA->id}");
    $this->travel(61)->minutes();
    inbound($this->phone, 'hola de nuevo');

    expect(collect(sentPayloads())->where('type', 'interactive'))->toHaveCount(1)
        ->and(WhatsAppSession::where('phone', $this->phone)->first()->active_context_key)->toBeNull();
});

it('conserva como máximo 5 mensajes en espera', function () {
    makeMember($this->storeA, $this->phone);
    makeMember($this->storeB, $this->phone);

    foreach (range(1, 7) as $i) {
        inbound($this->phone, "m{$i}");
    }

    $pending = WhatsAppSession::where('phone', $this->phone)->first()->pending_messages;
    expect(array_column($pending, 'body'))->toBe(['m3', 'm4', 'm5', 'm6', 'm7']);

    inbound($this->phone, 'Taller A', "ctx:store:{$this->storeA->id}");

    // Todos entran al historial en orden; solo el último recibe respuesta.
    expect(WhatsAppMessage::where('context_key', "store:{$this->storeA->id}")->where('role', 'user')->pluck('content')->all())
        ->toBe(['m3', 'm4', 'm5', 'm6', 'm7'])
        ->and($this->provider->calls)->toHaveCount(1);
});

it('con más de 3 opciones o etiquetas largas usa lista en lugar de botones', function () {
    $stores = Store::factory()->subscribed()->count(3)->sequence(fn ($s) => ['name' => "Servicio Automotriz Número {$s->index}"])->create();
    foreach ($stores as $store) {
        makeMember($store, $this->phone);
    }
    app(IdentityService::class)->registerOwner($this->phone);

    inbound($this->phone, 'hola');

    $menu = collect(sentPayloads())->last();
    expect($menu['interactive']['type'])->toBe('list')
        ->and(lastMenuIds())->toHaveCount(4)
        ->and(lastMenuIds())->toContain('ctx:owner');
});

it('la IA no puede cambiar el contexto: el texto "ctx:..." escrito no es una selección', function () {
    makeMember($this->storeA, $this->phone);
    app(IdentityService::class)->registerOwner($this->phone);

    inbound($this->phone, 'ctx:owner');

    expect(Conversation::count())->toBe(0)
        ->and(WhatsAppSession::where('phone', $this->phone)->first()->active_context_key)->toBeNull();
});

describe('concurrencia', function () {
    // createOrFirst intenta SIEMPRE el INSERT primero: la segunda llamada
    // choca con el índice único y recupera la fila existente, que es
    // exactamente el camino de un proceso concurrente que perdió la carrera.
    it('dos creaciones de la misma conversación devuelven la misma fila', function () {
        $context = ConversationContext::workshop($this->storeA);

        $first = Conversation::forContext($context, $this->phone);
        $second = Conversation::forContext($context, $this->phone);

        expect($second->id)->toBe($first->id)
            ->and(Conversation::count())->toBe(1);
    });

    it('el índice único impide duplicar (teléfono, contexto) aunque se salte el modelo', function () {
        Conversation::forContext(ConversationContext::guest(), $this->phone);

        expect(fn () => \Illuminate\Support\Facades\DB::table('conversations')->insert([
            'customer_phone' => $this->phone, 'context_type' => 'guest', 'context_key' => 'guest',
            'bot_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]))->toThrow(QueryException::class);
    });

    it('la sesión por teléfono también es única', function () {
        WhatsAppSession::forPhone($this->phone);
        WhatsAppSession::forPhone('+57 300 111 2233');
        WhatsAppSession::touchInbound($this->phone);

        expect(WhatsAppSession::count())->toBe(1);
    });

    it('webhooks simultáneos del mismo contacto no duplican conversaciones', function () {
        makeMember($this->storeA, $this->phone);
        config(['services.whatsapp.app_secret' => TEST_META_APP_SECRET]);

        postMetaWebhook(metaPayload(
            metaChange(TEST_CENTRAL_PNID, [metaTextMessage($this->phone, 'uno')]),
            metaChange(TEST_CENTRAL_PNID, [metaTextMessage($this->phone, 'dos')]),
        ))->assertOk();
        postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [metaTextMessage($this->phone, 'tres')])))->assertOk();

        expect(Conversation::where('customer_phone', $this->phone)->count())->toBe(1)
            ->and(WhatsAppMessage::where('role', 'user')->count())->toBe(3);
    });
});

it('ContextResolver devuelve estado de selección sin depender de la IA', function () {
    makeMember($this->storeA, $this->phone);
    makeMember($this->storeB, $this->phone);

    $resolution = app(ContextResolver::class)->resolve($this->phone, new \App\Services\Conversations\InboundMessage('hola', 'text', null, 'wamid.r'));

    expect($resolution->hasContext())->toBeFalse()
        ->and($resolution->status)->toBe(\App\Services\Conversations\ContextResolution::SELECTION_REQUIRED)
        ->and(array_map(fn ($c) => $c->key(), $resolution->options))->toBe(["store:{$this->storeA->id}", "store:{$this->storeB->id}"]);
});
