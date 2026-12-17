<?php

/*
 * H-16 — alcance de las consultas de órdenes (find_work_orders).
 *
 * Una pregunta general («¿qué órdenes tenemos abiertas?») es de TODO el
 * taller; el filtro por placa solo se aplica si llega el argumento plate.
 * El resultado trae scope, calculado por el backend con los filtros
 * realmente aplicados.
 *
 * La IA está falseada (ScriptedAIProvider): estas pruebas verifican el
 * contrato (definición, instrucciones, backend), NO la decisión del modelo
 * real de enviar o no la placa. Eso se valida por WhatsApp real.
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WorkOrder;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\AI\Tools\WorkshopTools;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderReportService;
use App\Services\Workshop\WorkOrderService;
use App\Services\Workshop\WorkshopButtonHandler;
use App\Services\Workshop\WorkshopQueryService;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScriptedAIProvider;

const H16_MECHANIC = '573109999916';
const H16_OTHER_MECHANIC = '573109999917';

beforeEach(function () {
    config(['services.whatsapp.graph_version' => 'v20.0', 'ai.agent.primary.api_key' => 'sk-test']);
    Http::fake(fn () => Http::response(['messages' => [['id' => 'wamid.h16.' . uniqid('', true)]]]));

    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller H16']);
    $this->mechanic = StoreManager::create(['store_id' => $this->store->id, 'phone' => H16_MECHANIC, 'name' => 'Luis']);
    $this->actor = WorkOrderActor::whatsapp($this->mechanic);

    $this->otherStore = Store::factory()->subscribed()->create(['name' => 'Otro taller']);
    $this->otherActor = WorkOrderActor::whatsapp(StoreManager::create(['store_id' => $this->otherStore->id, 'phone' => H16_OTHER_MECHANIC, 'name' => 'Ana']));
});

function h16Order(string $plate, ?WorkOrderActor $actor = null): WorkOrder
{
    return app(WorkOrderService::class)->register($actor ?? test()->actor, ['plate' => $plate, 'services' => [['description' => 'Aceite', 'cost' => 100]]])->order;
}

function h16Finalized(string $plate): WorkOrder
{
    $order = h16Order($plate);

    return app(WorkOrderService::class)->finalize($order, test()->actor, $order->revision)->order;
}

/** Ejecuta la herramienta directamente (sin IA). */
function h16Find(array $args = []): array
{
    $tools = new WorkshopTools(
        test()->mechanic,
        null,
        app(WorkOrderService::class),
        app(WorkOrderReportService::class),
        app(WorkshopQueryService::class),
        app(WorkOrderDraftService::class),
        app(WorkshopButtonHandler::class),
    );

    return $tools->execute(WorkshopTools::FIND_WORK_ORDERS, json_encode($args ?: new stdClass));
}

/** Un turno completo por WhatsApp con la IA guionada. */
function h16Agent(string $text, array $script): ScriptedAIProvider
{
    $provider = new ScriptedAIProvider('openai', ...$script);
    app()->instance(AIProviderInterface::class, $provider);
    app()->call([new ProcessWhatsAppMessage(H16_MECHANIC, $text, 'wamid.' . uniqid('', true)), 'handle']);

    return $provider;
}

/** Resultados de las herramientas devueltos a la IA en el turno. */
function h16Results(ScriptedAIProvider $provider): array
{
    return collect(end($provider->calls)['messages'])
        ->where('role', 'tool')
        ->map(fn ($m) => json_decode($m['content'], true))
        ->values()
        ->all();
}

function h16Plates(array $result): array
{
    return collect($result['data']['orders'])->pluck('plate')->unique()->sort()->values()->all();
}

// ── 1. Definición e instrucciones ───────────────────────────────────────

it('H-16: la definición de find_work_orders fija el alcance general sin plate y restringe cuándo enviar la placa', function () {
    $tools = new WorkshopTools($this->mechanic, null, app(WorkOrderService::class), app(WorkOrderReportService::class), app(WorkshopQueryService::class), app(WorkOrderDraftService::class), app(WorkshopButtonHandler::class));
    $definition = collect($tools->definitions())->first(fn ($d) => ($d['function']['name'] ?? $d['name'] ?? null) === WorkshopTools::FIND_WORK_ORDERS);
    $function = $definition['function'] ?? $definition;

    expect($function['description'])
        ->toContain('sin plate ni order_id consulta TODO el taller')
        ->toContain('nunca heredes una placa anterior')
        ->toContain('El resultado trae scope')
        ->toContain('«Todo el taller», «Vehículo ABC123» u «Orden #N»')
        ->and($function['parameters']['properties']['plate']['description'])
        ->toContain('Envíala SOLO si el mecánico pide un vehículo concreto')
        ->toContain('se refiere inequívocamente a uno ya mencionado («esa», «ese carro»)')
        ->toContain('En una pregunta general, nunca la tomes de mensajes anteriores ni de una propuesta pendiente')
        ->and($function['parameters'])->not->toHaveKey('required');
});

it('H-16: las instrucciones distinguen consulta general y específica, piden comunicar scope y solo confirman placa si se filtró por ella', function () {
    $tools = new WorkshopTools($this->mechanic, null, app(WorkOrderService::class), app(WorkOrderReportService::class), app(WorkshopQueryService::class), app(WorkOrderDraftService::class), app(WorkshopButtonHandler::class));
    $prompt = $tools->instructions();

    expect($prompt)
        ->not->toContain('la placa puede ser otra')
        ->toContain('una pregunta GENERAL')
        ->toContain('es de TODO el taller: llama find_work_orders SIN plate ni order_id, aunque antes se haya hablado de un vehículo o haya propuestas pendientes de alguna placa')
        ->toContain('Usa plate solo si el mecánico pide un vehículo concreto o se refiere inequívocamente a uno ya mencionado')
        ->toContain('indica su alcance con el valor de scope, tal cual')
        ->toContain('Si la consulta no encuentra órdenes y buscaste por placa (scope «Vehículo …»)')
        ->toContain('Si buscaste por número de orden (scope «Orden #N»), di que esa orden no se encontró en el taller')
        ->toContain('Si la consulta era de todo el taller, di que no hay órdenes en el taller con esos filtros y no pidas confirmar ninguna placa');
});

// ── 2. Consulta general con JFT611 en el contexto ───────────────────────

it('H-16: consulta general con JFT611 en el historial y en una propuesta pendiente devuelve las abiertas de todas las placas, sin filters.plate', function () {
    $jft = h16Order('JFT611');
    $hsz = h16Order('HSZ039');
    $abc = h16Order('ABC123');
    $finalized = h16Finalized('FIN111');

    // Turno previo: se habló de JFT611 (queda en el historial).
    h16Agent('¿cómo va JFT611?', [
        ScriptedAIProvider::tool(WorkshopTools::FIND_WORK_ORDERS, ['plate' => 'JFT611']),
        ScriptedAIProvider::text("JFT611 tiene la Orden #{$jft->id} abierta."),
    ]);
    // Propuesta pendiente de JFT611 (aparece en el prompt de sistema).
    app(WorkOrderDraftService::class)->propose($this->actor, ['plate' => 'JFT611']);

    $provider = h16Agent('¿Qué órdenes tenemos abiertas?', [
        ScriptedAIProvider::tool(WorkshopTools::FIND_WORK_ORDERS, ['status' => 'open']),
        ScriptedAIProvider::text('ok'),
    ]);
    $messages = $provider->calls[0]['messages'];
    $result = h16Results($provider)[0];

    // El contexto SÍ contenía JFT611 (historial y propuesta pendiente)…
    expect(collect($messages)->where('role', 'assistant')->pluck('content')->implode("\n"))->toContain('JFT611')
        ->and($messages[0]['content'])->toContain('"plate":"JFT611"')
        // …y el backend no lo heredó: todas las abiertas del taller.
        ->and($result['ok'])->toBeTrue()
        ->and($result['data']['filters'])->toBe(['status' => 'open'])
        ->and($result['data']['filters'])->not->toHaveKey('plate')
        ->and($result['data']['scope'])->toBe('Todo el taller')
        ->and($result['data']['count'])->toBe(3)
        ->and(h16Plates($result))->toBe(['ABC123', 'HSZ039', 'JFT611'])
        ->and(array_column($result['data']['orders'], 'order_id'))->toContain($jft->id, $hsz->id, $abc->id)->not->toContain($finalized->id)
        ->and($result['data'])->not->toHaveKey('last_mileage');
});

// ── 3. Consulta específica sin cambios ──────────────────────────────────

it('H-16: la consulta específica por JFT611 conserva el filtro y devuelve solo sus órdenes', function () {
    $jft1 = h16Order('JFT611');
    $jft2 = h16Order('JFT611');
    h16Order('HSZ039');

    $provider = h16Agent('¿Qué órdenes abiertas tiene JFT611?', [
        ScriptedAIProvider::tool(WorkshopTools::FIND_WORK_ORDERS, ['plate' => 'jft 611', 'status' => 'open']),
        ScriptedAIProvider::text('ok'),
    ]);
    $result = h16Results($provider)[0];

    expect($result['data']['filters'])->toMatchArray(['plate' => 'JFT611', 'status' => 'open'])
        ->and($result['data']['scope'])->toBe('Vehículo JFT611')
        ->and($result['data']['count'])->toBe(2)
        ->and(h16Plates($result))->toBe(['JFT611'])
        ->and(array_column($result['data']['orders'], 'order_id'))->toEqualCanonicalizing([$jft1->id, $jft2->id])
        ->and($result['data'])->toHaveKey('last_mileage');
});

// ── 4. scope según los filtros realmente aplicados ──────────────────────

it('H-16: scope refleja los filtros que el backend aplicó', function (callable $args, callable $expected) {
    $jft = h16Order('JFT611');
    h16Order('HSZ039');

    $result = h16Find($args($jft));

    expect($result['ok'])->toBeTrue()
        ->and($result['data']['scope'])->toBe($expected($jft));
})->with([
    'sin filtros' => [fn () => [], fn () => 'Todo el taller'],
    'solo estado' => [fn () => ['status' => 'open'], fn () => 'Todo el taller'],
    'periodo' => [fn () => ['date_from' => now()->subDays(3)->format('Y-m-d')], fn () => 'Todo el taller'],
    'placa vacía (no se aplica)' => [fn () => ['plate' => ''], fn () => 'Todo el taller'],
    'placa normalizada' => [fn () => ['plate' => 'jft-611'], fn () => 'Vehículo JFT611'],
    'placa y estado' => [fn () => ['plate' => 'JFT611', 'status' => 'finalized'], fn () => 'Vehículo JFT611'],
    'número de orden' => [fn ($o) => ['order_id' => $o->id], fn ($o) => "Orden #{$o->id}"],
    'orden y placa' => [fn ($o) => ['order_id' => $o->id, 'plate' => 'JFT611'], fn ($o) => "Orden #{$o->id}"],
]);

it('H-16: un filtro inválido no devuelve scope ni resultados', function () {
    $result = h16Find(['plate' => '---']);

    expect($result['ok'])->toBeFalse()
        ->and($result['error']['code'])->toBe('invalid_filters')
        ->and($result)->not->toHaveKey('data');
});

// ── 5. Aislamiento entre talleres ───────────────────────────────────────

it('H-16: ni la consulta general ni la específica devuelven órdenes de otro taller', function () {
    $own = h16Order('JFT611');
    $ownOther = h16Order('HSZ039');
    $foreignSame = h16Order('JFT611', $this->otherActor);
    $foreignOther = h16Order('ZZZ999', $this->otherActor);

    $general = h16Find(['status' => 'open']);
    $specific = h16Find(['plate' => 'JFT611', 'status' => 'open']);
    $foreignId = h16Find(['order_id' => $foreignSame->id]);

    expect(array_column($general['data']['orders'], 'order_id'))->toEqualCanonicalizing([$own->id, $ownOther->id])
        ->and($general['data']['count'])->toBe(2)
        ->and($general['data']['scope'])->toBe('Todo el taller')
        ->and(array_column($specific['data']['orders'], 'order_id'))->toBe([$own->id])
        ->and($specific['data']['count'])->toBe(1)
        ->and($foreignId['data']['count'])->toBe(0)
        ->and($foreignId['data']['orders'])->toBe([])
        ->and(array_column($general['data']['orders'], 'order_id'))->not->toContain($foreignSame->id, $foreignOther->id);
});

// ── 6. Más de cinco órdenes ─────────────────────────────────────────────

it('H-16: con más de cinco órdenes abiertas la consulta general conserva count y has_more', function () {
    foreach (['AAA111', 'BBB222', 'CCC333', 'DDD444', 'EEE555', 'FFF666', 'JFT611'] as $plate) {
        h16Order($plate);
    }

    $first = h16Find(['status' => 'open']);
    $second = h16Find(['status' => 'open', 'offset' => $first['data']['next_offset']]);

    expect($first['data'])->toMatchArray(['count' => 7, 'has_more' => true, 'next_offset' => 5, 'limit' => 5, 'scope' => 'Todo el taller'])
        ->and($first['data']['orders'])->toHaveCount(5)
        ->and($second['data'])->toMatchArray(['count' => 7, 'has_more' => false, 'next_offset' => null, 'scope' => 'Todo el taller'])
        ->and($second['data']['orders'])->toHaveCount(2)
        ->and(array_unique(array_merge(array_column($first['data']['orders'], 'order_id'), array_column($second['data']['orders'], 'order_id'))))->toHaveCount(7);
});

// ── 7. Consulta general sin resultados ──────────────────────────────────

it('H-16: una consulta general sin resultados es de todo el taller y no lleva placa que confirmar', function () {
    h16Finalized('JFT611');
    h16Order('ABC123', $this->otherActor);

    $provider = h16Agent('¿Qué órdenes tenemos abiertas?', [
        ScriptedAIProvider::tool(WorkshopTools::FIND_WORK_ORDERS, ['status' => 'open']),
        ScriptedAIProvider::text('No hay órdenes abiertas en el taller.'),
    ]);
    $result = h16Results($provider)[0];

    expect($result['ok'])->toBeTrue()
        ->and($result['data'])->toMatchArray(['count' => 0, 'has_more' => false, 'scope' => 'Todo el taller', 'filters' => ['status' => 'open']])
        ->and($result['data']['orders'])->toBe([])
        ->and($result['data'])->not->toHaveKey('last_mileage')
        // La regla que recibe la IA: sin filtro de placa no se pide confirmar placa.
        ->and($provider->calls[0]['messages'][0]['content'])->toContain('Si la consulta era de todo el taller, di que no hay órdenes en el taller con esos filtros y no pidas confirmar ninguna placa');
});
