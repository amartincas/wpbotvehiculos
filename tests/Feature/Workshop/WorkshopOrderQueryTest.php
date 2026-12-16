<?php

/*
 * Consultas de órdenes del taller por WhatsApp (find_work_orders): filtros
 * por placa, orden, cliente y periodo; totales calculados por el backend
 * sobre todas las coincidencias; paginación; aislamiento entre talleres.
 */

use App\Models\Store;
use App\Models\StoreManager;
use App\Models\WorkOrder;
use App\Services\AI\Tools\WorkshopTools;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderReportService;
use App\Services\Workshop\WorkOrderService;
use App\Services\Workshop\WorkshopButtonHandler;
use App\Services\Workshop\WorkshopQueryService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);
    // 10:00 en Bogotá (UTC-5); la app corre en UTC en las pruebas.
    $this->travelTo(CarbonImmutable::parse('2026-12-15 15:00:00', 'UTC'));

    $this->storeA = Store::factory()->subscribed()->create(['name' => 'Taller A']);
    $this->storeB = Store::factory()->subscribed()->create(['name' => 'Taller B']);
    $this->mechanicA = StoreManager::create(['store_id' => $this->storeA->id, 'phone' => '573101111111', 'name' => 'Mecánico A']);
    $this->mechanicB = StoreManager::create(['store_id' => $this->storeB->id, 'phone' => '573102222222', 'name' => 'Mecánico B']);
});

function oqOrder(StoreManager $manager, string $plate, array $services = [['description' => 'Aceite', 'cost' => 100]], array $extra = []): WorkOrder
{
    return app(WorkOrderService::class)->register(WorkOrderActor::whatsapp($manager), ['plate' => $plate, 'services' => $services] + $extra)->order;
}

function oqFind(StoreManager $manager, array $args = []): array
{
    $tools = new WorkshopTools(
        $manager,
        null,
        app(WorkOrderService::class),
        app(WorkOrderReportService::class),
        app(WorkshopQueryService::class),
        app(WorkOrderDraftService::class),
        app(WorkshopButtonHandler::class),
    );

    return $tools->execute(WorkshopTools::FIND_WORK_ORDERS, json_encode($args ?: new stdClass));
}

function oqIds(array $result): array
{
    return array_column($result['data']['orders'], 'order_id');
}

it('compatibilidad: sin filtros o solo con placa responde como antes (más recientes primero, 5 por defecto, mismos campos)', function () {
    $orders = collect(range(1, 7))->map(fn ($i) => oqOrder($this->mechanicA, 'ABC123', extra: ['service_date' => "2026-12-0{$i}"]));
    oqOrder($this->mechanicA, 'XYZ987');

    $byPlate = oqFind($this->mechanicA, ['plate' => 'abc 123']);
    $all = oqFind($this->mechanicA);

    expect($byPlate['ok'])->toBeTrue()
        ->and(oqIds($byPlate))->toBe($orders->reverse()->take(5)->pluck('id')->values()->all())
        ->and(array_keys($byPlate['data']['orders'][0]))->toContain('order_id', 'plate', 'service_date', 'mileage', 'services', 'total', 'customer_name', 'customer_phone', 'report_status', 'report_authorized', 'created_at')
        ->and($byPlate['data'])->toMatchArray(['count' => 7, 'has_more' => true, 'next_offset' => 5, 'limit' => 5, 'offset' => 0])
        ->and($all['data']['count'])->toBe(8)
        ->and($all['data'])->not->toHaveKey('last_mileage')
        ->and(oqFind($this->mechanicA, ['plate' => 'ABC123', 'limit' => 50])['data']['limit'])->toBe(20);
});

it('busca directamente por número de orden, por placa y por cliente (nombre o teléfono)', function () {
    $ana = oqOrder($this->mechanicA, 'ABC123', extra: ['customer_name' => 'Ana María Pérez', 'customer_phone' => '573001112233']);
    $luis = oqOrder($this->mechanicA, 'XYZ987', extra: ['customer_name' => 'Luis Gómez', 'customer_phone' => '573004445566']);

    expect(oqIds(oqFind($this->mechanicA, ['order_id' => $luis->id])))->toBe([$luis->id])
        ->and(oqIds(oqFind($this->mechanicA, ['plate' => 'XYZ987'])))->toBe([$luis->id])
        ->and(oqIds(oqFind($this->mechanicA, ['customer' => 'maría'])))->toBe([$ana->id])
        ->and(oqIds(oqFind($this->mechanicA, ['customer' => 'LUIS g'])))->toBe([$luis->id])
        ->and(oqIds(oqFind($this->mechanicA, ['customer' => '+57 300 111 2233'])))->toBe([$ana->id])
        ->and(oqIds(oqFind($this->mechanicA, ['customer' => '3004445566'])))->toBe([$luis->id])
        // Filtros combinados: se aplican todos.
        ->and(oqFind($this->mechanicA, ['order_id' => $luis->id, 'plate' => 'ABC123'])['data']['count'])->toBe(0)
        ->and(oqFind($this->mechanicA, ['order_id' => 999999])['data']['count'])->toBe(0);
});

it('un teléfono corto no mezcla clientes que comparten la terminación; con 10 dígitos encuentra el correspondiente', function () {
    $first = oqOrder($this->mechanicA, 'ABC123', [['description' => 'Aceite', 'cost' => 100]], ['customer_phone' => '573001112233']);
    $second = oqOrder($this->mechanicA, 'XYZ987', [['description' => 'Frenos', 'cost' => 300]], ['customer_phone' => '573101112233']);

    $short = oqFind($this->mechanicA, ['customer' => '1112233'])['data'];
    $nine = oqFind($this->mechanicA, ['customer' => '001112233'])['data'];

    expect($short)->toMatchArray(['count' => 0, 'total_sum' => null, 'filters' => ['customer' => ['phone' => '1112233']]])
        ->and($nine['count'])->toBe(0)
        ->and(oqFind($this->mechanicA, ['customer' => '3001112233'])['data'])->toMatchArray(['count' => 1, 'total_sum' => 100.0])
        ->and(oqIds(oqFind($this->mechanicA, ['customer' => '3001112233'])))->toBe([$first->id])
        ->and(oqIds(oqFind($this->mechanicA, ['customer' => '310 111 2233'])))->toBe([$second->id]);
});

it('ningún filtro devuelve órdenes de otro taller', function (array $args) {
    $own = oqOrder($this->mechanicA, 'ABC123', extra: ['customer_name' => 'Ana Pérez', 'customer_phone' => '573001112233', 'mileage' => 1000, 'service_date' => '2026-12-10']);
    $foreign = oqOrder($this->mechanicB, 'ABC123', [['description' => 'Frenos de B', 'cost' => 900]], ['customer_name' => 'Ana Pérez', 'customer_phone' => '573001112233', 'mileage' => 5000, 'service_date' => '2026-12-12']);

    $args = array_map(fn ($v) => $v === ':foreign' ? $foreign->id : $v, $args);
    $result = oqFind($this->mechanicA, $args)['data'];

    expect(oqIds(['data' => $result]))->not->toContain($foreign->id)
        ->and($result['count'])->toBeLessThanOrEqual(1)
        ->and($result['total_sum'] ?? 0)->not->toBe(900.0)
        ->and(isset($result['last_mileage']) ? $result['last_mileage']['order_id'] : $own->id)->toBe($own->id);
})->with([
    'placa' => [['plate' => 'ABC123']],
    'orden ajena' => [['order_id' => ':foreign']],
    'cliente por nombre' => [['customer' => 'Ana']],
    'cliente por teléfono' => [['customer' => '573001112233']],
    'periodo atendidas' => [['date_from' => '2026-12-01', 'date_to' => '2026-12-31']],
    'periodo registradas' => [['date_from' => '2026-12-01', 'date_basis' => 'created_at']],
    'sin filtros' => [[]],
]);

it('rangos inclusivos por fecha de servicio (atendidas)', function () {
    $d9 = oqOrder($this->mechanicA, 'ABC123', extra: ['service_date' => '2026-12-09']);
    $d10 = oqOrder($this->mechanicA, 'ABC123', extra: ['service_date' => '2026-12-10']);
    $d12 = oqOrder($this->mechanicA, 'ABC123', extra: ['service_date' => '2026-12-12']);
    $d13 = oqOrder($this->mechanicA, 'ABC123', extra: ['service_date' => '2026-12-13']);

    $range = oqFind($this->mechanicA, ['date_from' => '2026-12-10', 'date_to' => '2026-12-12']);

    expect(oqIds($range))->toBe([$d12->id, $d10->id])
        ->and($range['data']['filters'])->toMatchArray(['date_basis' => 'service_date', 'date_from' => '2026-12-10', 'date_to' => '2026-12-12'])
        ->and(oqIds(oqFind($this->mechanicA, ['date_from' => '2026-12-09', 'date_to' => '2026-12-09'])))->toBe([$d9->id])
        // Sin date_to: hasta hoy (fecha local del taller).
        ->and(oqFind($this->mechanicA, ['date_from' => '2026-12-13'])['data'])->toMatchArray(['count' => 1, 'filters' => ['date_basis' => 'service_date', 'date_from' => '2026-12-13', 'date_to' => '2026-12-15']])
        ->and(oqIds(oqFind($this->mechanicA, ['date_from' => '2026-12-13'])))->toBe([$d13->id]);
});

it('atendidas vs registradas hoy respetan los límites del día en Bogotá', function () {
    // 14-dic 23:59:59 en Bogotá = 15-dic 04:59:59 UTC.
    $this->travelTo(CarbonImmutable::parse('2026-12-15 04:59:59', 'UTC'));
    $lateOn14 = oqOrder($this->mechanicA, 'ABC123');

    // 15-dic 00:00:00 en Bogotá = 15-dic 05:00:00 UTC; atendida el 14, registrada el 15.
    $this->travelTo(CarbonImmutable::parse('2026-12-15 05:00:00', 'UTC'));
    $backdated = oqOrder($this->mechanicA, 'ABC123', extra: ['service_date' => '2026-12-14']);
    $earlyOn15 = oqOrder($this->mechanicA, 'XYZ987');

    $this->travelTo(CarbonImmutable::parse('2026-12-16 04:59:00', 'UTC')); // 15-dic 23:59 en Bogotá
    $registeredToday = oqFind($this->mechanicA, ['date_from' => '2026-12-15', 'date_to' => '2026-12-15', 'date_basis' => 'created_at']);
    $servedToday = oqFind($this->mechanicA, ['date_from' => '2026-12-15', 'date_to' => '2026-12-15']);
    $registered14 = oqFind($this->mechanicA, ['date_from' => '2026-12-14', 'date_to' => '2026-12-14', 'date_basis' => 'created_at']);

    expect($lateOn14->service_date->format('Y-m-d'))->toBe('2026-12-14')
        ->and($earlyOn15->service_date->format('Y-m-d'))->toBe('2026-12-15')
        ->and(oqIds($registeredToday))->toEqualCanonicalizing([$backdated->id, $earlyOn15->id])
        ->and(oqIds($servedToday))->toBe([$earlyOn15->id])
        ->and(oqIds($registered14))->toBe([$lateOn14->id])
        ->and($registeredToday['data']['orders'][0]['created_at'])->toBe('2026-12-15 00:00');
});

it('conteo y total se calculan sobre todas las coincidencias, distinguiendo costos completos, parciales y ausentes', function () {
    oqOrder($this->mechanicA, 'ABC123', [['description' => 'Aceite', 'cost' => 100], ['description' => 'Filtro', 'cost' => 50.5]]);
    oqOrder($this->mechanicA, 'ABC123', [['description' => 'Frenos', 'cost' => 80], ['description' => 'Revisión']]);
    oqOrder($this->mechanicA, 'XYZ987', [['description' => 'Lavado']]);
    oqOrder($this->mechanicB, 'ABC123', [['description' => 'Ajeno', 'cost' => 1000]]);

    $page = oqFind($this->mechanicA, ['limit' => 1])['data'];
    $complete = oqFind($this->mechanicA, ['customer' => null, 'plate' => 'ABC123', 'limit' => 1, 'offset' => 1])['data'];

    expect($page)->toMatchArray([
        'count' => 3,
        'total_sum' => 230.5,
        'total_is_partial' => true,
        'orders_without_cost' => 1,
        'orders_with_partial_cost' => 1,
        'has_more' => true,
        'next_offset' => 1,
    ])->and($page['orders'])->toHaveCount(1)
        ->and($complete)->toMatchArray(['count' => 2, 'total_sum' => 230.5, 'orders_with_partial_cost' => 1, 'orders_without_cost' => 0]);

    $onlyComplete = oqFind($this->mechanicA, ['order_id' => WorkOrder::where('store_id', $this->storeA->id)->orderBy('id')->value('id')])['data'];
    $noCost = oqFind($this->mechanicA, ['plate' => 'XYZ987'])['data'];
    $none = oqFind($this->mechanicA, ['plate' => 'NOEXISTE'])['data'];

    expect($onlyComplete)->toMatchArray(['count' => 1, 'total_sum' => 150.5, 'total_is_partial' => false])
        ->and($noCost)->toMatchArray(['count' => 1, 'total_sum' => null, 'total_is_partial' => true, 'orders_without_cost' => 1])
        ->and($none)->toMatchArray(['count' => 0, 'total_sum' => null, 'total_is_partial' => false, 'has_more' => false, 'next_offset' => null]);
});

it('último kilometraje no nulo por fecha de servicio e id, solo de este taller', function () {
    oqOrder($this->mechanicA, 'ABC123', extra: ['service_date' => '2026-12-01', 'mileage' => 10000]);
    $tieFirst = oqOrder($this->mechanicA, 'ABC123', extra: ['service_date' => '2026-12-05', 'mileage' => 14000]);
    $tieLast = oqOrder($this->mechanicA, 'ABC123', extra: ['service_date' => '2026-12-05', 'mileage' => 15000]);
    oqOrder($this->mechanicA, 'ABC123', extra: ['service_date' => '2026-12-10']); // la más reciente, sin kilometraje
    oqOrder($this->mechanicB, 'ABC123', extra: ['service_date' => '2026-12-14', 'mileage' => 99000]);

    expect(oqFind($this->mechanicA, ['plate' => 'ABC123'])['data']['last_mileage'])
        ->toBe(['mileage' => 15000, 'order_id' => $tieLast->id, 'service_date' => '2026-12-05'])
        ->and($tieFirst->id)->toBeLessThan($tieLast->id)
        ->and(oqFind($this->mechanicA, ['plate' => 'XYZ987'])['data']['last_mileage'])->toBeNull();
});

it('la paginación recorre un historial de más de 20 órdenes sin duplicados ni omisiones', function () {
    $ids = collect(range(1, 25))->map(fn ($i) => oqOrder($this->mechanicA, 'ABC123', extra: ['service_date' => '2026-12-' . str_pad((string) (1 + $i % 3), 2, '0', STR_PAD_LEFT)])->id);
    oqOrder($this->mechanicA, 'XYZ987');

    $first = oqFind($this->mechanicA, ['plate' => 'ABC123', 'limit' => 20])['data'];
    $second = oqFind($this->mechanicA, ['plate' => 'ABC123', 'limit' => 20, 'offset' => $first['next_offset']])['data'];
    $seen = array_merge(array_column($first['orders'], 'order_id'), array_column($second['orders'], 'order_id'));

    expect($first)->toMatchArray(['count' => 25, 'has_more' => true, 'next_offset' => 20])
        ->and($first['orders'])->toHaveCount(20)
        ->and($second)->toMatchArray(['count' => 25, 'has_more' => false, 'next_offset' => null])
        ->and($second['orders'])->toHaveCount(5)
        ->and($seen)->toHaveCount(25)
        ->and(array_unique($seen))->toHaveCount(25)
        ->and($seen)->toEqualCanonicalizing($ids->all())
        ->and(oqFind($this->mechanicA, ['plate' => 'ABC123', 'offset' => 30])['data'])->toMatchArray(['count' => 25, 'orders' => [], 'has_more' => false]);
});

it('rechaza filtros inválidos o demasiado amplios sin consultar nada', function (array $args, string $code) {
    oqOrder($this->mechanicA, 'ABC123');

    $result = oqFind($this->mechanicA, $args);

    expect($result['ok'])->toBeFalse()
        ->and($result['error']['code'])->toBe($code);
})->with([
    'fecha con otro formato' => [['date_from' => '15/12/2026'], 'invalid_filters'],
    'fecha inexistente' => [['date_from' => '2026-02-30'], 'invalid_filters'],
    'fin antes del inicio' => [['date_from' => '2026-12-10', 'date_to' => '2026-12-01'], 'invalid_filters'],
    'solo date_to' => [['date_to' => '2026-12-10'], 'invalid_filters'],
    'periodo de más de 366 días' => [['date_from' => '2025-01-01', 'date_to' => '2026-01-02'], 'range_too_wide'],
    'date_basis desconocido' => [['date_from' => '2026-12-01', 'date_basis' => 'updated_at'], 'invalid_filters'],
    'offset negativo' => [['offset' => -1], 'invalid_filters'],
    'cliente muy corto' => [['customer' => 'An'], 'invalid_filters'],
    'cliente sin letras ni teléfono' => [['customer' => '12345'], 'invalid_filters'],
    'orden no numérica' => [['order_id' => 'abc'], 'invalid_filters'],
    'placa sin caracteres válidos' => [['plate' => '---'], 'invalid_filters'],
]);

it('la definición de find_work_orders expone los filtros, la paginación y el criterio atendidas/registradas', function () {
    $tools = new WorkshopTools($this->mechanicA, null, app(WorkOrderService::class), app(WorkOrderReportService::class), app(WorkshopQueryService::class), app(WorkOrderDraftService::class), app(WorkshopButtonHandler::class));
    $definition = collect($tools->definitions())->first(fn ($d) => ($d['function']['name'] ?? $d['name'] ?? null) === WorkshopTools::FIND_WORK_ORDERS);
    $json = json_encode($definition, JSON_UNESCAPED_UNICODE);

    foreach (['plate', 'order_id', 'customer', 'date_from', 'date_to', 'date_basis', 'limit', 'offset', 'total_is_partial', 'next_offset', 'last_mileage'] as $needle) {
        expect($json)->toContain($needle);
    }
});

it('las instrucciones exigen consultar en cada pregunta, confirmar la placa sin resultados y no repetir mensajes del sistema', function () {
    $tools = new WorkshopTools($this->mechanicA, null, app(WorkOrderService::class), app(WorkOrderReportService::class), app(WorkshopQueryService::class), app(WorkOrderDraftService::class), app(WorkshopButtonHandler::class));
    $prompt = $tools->instructions();

    expect($prompt)
        ->toContain('llama find_work_orders en ESTE turno, aunque en la conversación ya haya una respuesta anterior')
        ->toContain('Nunca afirmes que no hay órdenes sin haber consultado')
        ->toContain('di qué placa (o filtro) buscaste y pide al mecánico que la confirme')
        ->toContain('No repitas como tuyos los mensajes que el sistema envía al pulsar botones')
        ->toContain('Una orden FINALIZADA no admite cambios por este medio')
        ->toContain('Nunca digas que los cambios quedaron guardados');
});
