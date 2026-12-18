<?php

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Contact;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WorkOrder;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\Identity\IdentityService;
use App\Services\Owner\OwnerVehicleService;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScriptedAIProvider;

/*
| Ayudas de las pruebas del módulo del propietario. Meta y la IA están
| falseados (Http::fake / ScriptedAIProvider): verifican el backend y el
| contrato de las herramientas, NO la interpretación del modelo real.
*/

function ownFakeMeta(): void
{
    config(['services.whatsapp.graph_version' => 'v20.0', 'ai.agent.primary.api_key' => 'sk-test']);
    Http::fake(fn () => Http::response(['messages' => [['id' => 'wamid.own.' . uniqid('', true)]]]));
}

function ownWorkshop(string $name = 'Taller Uno', string $phone = '573101110001'): StoreManager
{
    $store = Store::factory()->subscribed()->create(['name' => $name]);

    return StoreManager::create(['store_id' => $store->id, 'phone' => $phone, 'name' => "Mecánico {$name}"]);
}

function ownOrder(StoreManager $manager, string $plate, ?string $customerPhone, array $extra = []): WorkOrder
{
    return app(WorkOrderService::class)->register(WorkOrderActor::whatsapp($manager), [
        'plate' => $plate,
        'services' => [['description' => "Trabajo en {$plate}", 'cost' => 100000]],
        'customer_phone' => $customerPhone,
    ] + $extra)->order;
}

function ownRegister(string $phone): Contact
{
    return app(IdentityService::class)->registerOwner($phone);
}

function ownLink(Contact $owner, string $plate): void
{
    app(OwnerVehicleService::class)->link($owner, $plate, 'wamid.test-link');
}

/** Un turno por WhatsApp con la IA guionada. */
function ownSay(string $phone, string $text, array $script, ?string $wamid = null): ScriptedAIProvider
{
    $provider = new ScriptedAIProvider('openai', ...$script);
    app()->instance(AIProviderInterface::class, $provider);
    app()->call([new ProcessWhatsAppMessage($phone, $text, $wamid ?? 'wamid.' . uniqid('', true)), 'handle']);

    return $provider;
}

function ownPress(string $phone, string $replyId, ?string $wamid = null): void
{
    app()->call([new ProcessWhatsAppMessage($phone, 'opción', $wamid ?? 'wamid.' . uniqid('', true), 'interactive', null, $replyId), 'handle']);
}

/** Mensajes enviados a Meta para un teléfono. */
function ownSent(string $phone): array
{
    return Http::recorded(fn (HttpRequest $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/messages') && ($r->data()['to'] ?? null) === $phone)
        ->map(fn ($p) => $p[0]->data())->values()->all();
}

function ownLastSent(string $phone): ?array
{
    $sent = ownSent($phone);

    return $sent === [] ? null : end($sent);
}

function ownBody(?array $m): string
{
    return match ($m['type'] ?? null) {
        'interactive' => $m['interactive']['body']['text'],
        'text' => $m['text']['body'],
        default => '',
    };
}

/** Ids de los botones del último mensaje interactivo enviado. */
function ownButtons(string $phone): array
{
    $last = collect(ownSent($phone))->where('type', 'interactive')->last();

    return $last ? array_map(fn ($b) => $b['reply']['id'], $last['interactive']['action']['buttons']) : [];
}

function ownConfirmButton(string $phone): string
{
    return collect(ownButtons($phone))->first(fn ($id) => str_starts_with($id, 'own:ok:'));
}

/** Resultados de las herramientas devueltos a la IA en el turno. */
function ownResults(ScriptedAIProvider $provider): array
{
    return collect(end($provider->calls)['messages'])->where('role', 'tool')->map(fn ($m) => json_decode($m['content'], true))->values()->all();
}

function ownToolNames(ScriptedAIProvider $provider): array
{
    return array_column(array_column($provider->calls[0]['tools'], 'function'), 'name');
}

function ownScript(...$steps): array
{
    return $steps;
}

function ownTool(string $name, array $args = [], string $id = 'call_1')
{
    return ScriptedAIProvider::tool($name, $args, $id);
}

function ownText(string $text)
{
    return ScriptedAIProvider::text($text);
}
