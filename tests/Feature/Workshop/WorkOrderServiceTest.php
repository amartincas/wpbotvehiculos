<?php

/*
 * Registro de órdenes de trabajo (WorkOrderService): vehículo global,
 * cliente opcional, autorización declarada por el taller y procedencia.
 */

use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOwner;
use App\Models\WorkOrder;
use App\Models\WorkOrderReportDelivery;
use App\Models\WorkOrderReportAuthorization;
use App\Services\Workshop\ReportAuthorizationEvidence;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderException;
use App\Services\Workshop\WorkOrderService;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.report']]])]);

    $this->storeA = Store::factory()->subscribed()->create(['name' => 'Taller A']);
    $this->storeB = Store::factory()->subscribed()->create(['name' => 'Taller B']);
    $this->mechanicA = StoreManager::create(['store_id' => $this->storeA->id, 'phone' => '573101111111', 'name' => 'Mecánico A']);
    $this->mechanicB = StoreManager::create(['store_id' => $this->storeB->id, 'phone' => '573102222222', 'name' => 'Mecánico B']);
    $this->service = app(WorkOrderService::class);
});

function orderInput(array $overrides = []): array
{
    return [
        'plate' => 'abc-123',
        'services' => [['description' => 'Cambio de aceite', 'cost' => 85000], ['description' => 'Filtro de aire']],
        ...$overrides,
    ];
}

it('registra una orden con solo placa y un trabajo: fecha de hoy, sin cliente, informe pendiente', function () {
    $result = $this->service->register(WorkOrderActor::whatsapp($this->mechanicA, 'wamid.min'), [
        'plate' => 'XYZ987', 'services' => [['description' => 'Revisión de frenos']],
    ]);

    $order = $result->order;
    expect($result->created)->toBeTrue()
        ->and($order->service_date->toDateString())->toBe(now()->setTimezone($this->storeA->localTimezone())->toDateString())
        ->and($order->customer_phone)->toBeNull()
        ->and($order->customer_contact_id)->toBeNull()
        ->and($order->report_status)->toBe(WorkOrder::REPORT_PENDING)
        ->and($result->report)->toBeNull()
        ->and(WorkOrderReportDelivery::count())->toBe(0);
    Http::assertNothingSent();
});

it('guarda la orden estructurada con procedencia, vehículo global, trabajos y cliente no registrado', function () {
    $result = $this->service->register(WorkOrderActor::whatsapp($this->mechanicA, 'wamid.full'), orderInput([
        'service_date' => now()->subDays(2)->toDateString(),
        'mileage' => 85000,
        'customer_phone' => '+57 300 111 2233',
        'customer_name' => 'Ana',
        'brand' => 'Mazda', 'model' => '3', 'year' => 2018,
        'notes' => 'Revisar pastillas en 5.000 km',
        'next_service_mileage' => 90000,
    ]));

    $order = $result->order->fresh(['items', 'vehicle']);

    expect($order->store_id)->toBe($this->storeA->id)
        ->and($order->source)->toBe(WorkOrder::SOURCE_WHATSAPP)
        ->and($order->source_reference)->toBe('wamid.full')
        ->and($order->created_by_store_manager_id)->toBe($this->mechanicA->id)
        ->and($order->vehicle->only(['plate', 'brand', 'model', 'year']))->toBe(['plate' => 'ABC123', 'brand' => 'Mazda', 'model' => '3', 'year' => 2018])
        ->and($order->mileage)->toBe(85000)
        ->and($order->customer_phone)->toBe('573001112233')
        ->and($order->customer->isRegisteredOwner())->toBeFalse()
        ->and($order->items->map->only(['position', 'description', 'cost'])->all())->toBe([
            ['position' => 1, 'description' => 'Cambio de aceite', 'cost' => '85000.00'],
            ['position' => 2, 'description' => 'Filtro de aire', 'cost' => null],
        ])
        ->and($order->total())->toBe(85000.0)
        ->and($order->next_service_mileage)->toBe(90000)
        // Una sola identidad por teléfono; no se crea ningún User.
        ->and(Contact::where('phone', '573001112233')->count())->toBe(1)
        ->and(User::count())->toBe(0);
});

it('valida los datos obligatorios y no guarda nada si faltan', function (array $input, string $needle) {
    try {
        $this->service->register(WorkOrderActor::whatsapp($this->mechanicA), $input);
        $this->fail('Se esperaba WorkOrderException');
    } catch (WorkOrderException $e) {
        expect($e->errorCode)->toBe('invalid_data')
            ->and(implode(' ', $e->errors))->toContain($needle);
    }

    expect(WorkOrder::count())->toBe(0)->and(Vehicle::count())->toBe(0);
})->with([
    'sin placa' => [['services' => [['description' => 'x']]], 'placa'],
    'placa inválida' => [['plate' => 'A1', 'services' => [['description' => 'x']]], 'placa'],
    'sin trabajos' => [['plate' => 'ABC123', 'services' => []], 'al menos un trabajo'],
    'trabajo sin descripción' => [['plate' => 'ABC123', 'services' => [['cost' => 1000]]], 'descripción'],
    'fecha futura' => [['plate' => 'ABC123', 'services' => [['description' => 'x']], 'service_date' => '2099-01-01'], 'futura'],
    'teléfono inválido' => [['plate' => 'ABC123', 'services' => [['description' => 'x']], 'customer_phone' => '123'], 'teléfono'],
    'número de la plataforma' => [['plate' => 'ABC123', 'services' => [['description' => 'x']], 'customer_phone' => \Tests\TestCase::CENTRAL_DISPLAY_PHONE], 'plataforma'],
]);

it('el mismo vehículo acumula órdenes de distintos talleres, cada una con su procedencia', function () {
    $this->service->register(WorkOrderActor::whatsapp($this->mechanicA, 'wamid.a'), orderInput(['brand' => 'Mazda']));
    $this->service->register(WorkOrderActor::whatsapp($this->mechanicB, 'wamid.b'), orderInput(['plate' => 'ABC 123', 'brand' => 'Otra marca', 'model' => 'CX-5']));

    $vehicle = Vehicle::sole();

    expect($vehicle->workOrders()->withoutGlobalScope('store')->pluck('store_id')->sort()->values()->all())->toBe([$this->storeA->id, $this->storeB->id])
        // El segundo taller completa datos vacíos pero no sobrescribe los del primero.
        ->and($vehicle->brand)->toBe('Mazda')
        ->and($vehicle->model)->toBe('CX-5');
});

it('es idempotente por mensaje: reprocesar el mismo WAMID no duplica la orden', function () {
    $first = $this->service->register(WorkOrderActor::whatsapp($this->mechanicA, 'wamid.same'), orderInput());
    $again = $this->service->register(WorkOrderActor::whatsapp($this->mechanicA, 'wamid.same'), orderInput(['plate' => 'OTR999']));

    expect($again->created)->toBeFalse()
        ->and($again->order->id)->toBe($first->order->id)
        ->and(WorkOrder::count())->toBe(1);
});

it('no requiere confirmación del propietario: aprobada la orden y declarada después la autorización, el informe sale de inmediato', function () {
    approvedReportTemplate();
    $actor = WorkOrderActor::whatsapp($this->mechanicA, 'wamid.auto');
    $drafts = app(WorkOrderDraftService::class);
    $draft = $drafts->propose($actor, orderInput(['customer_phone' => '573001112233']))->draft;

    $order = $drafts->approve($draft, $draft->version, $actor)->order;
    expect($order->report_authorization_id)->toBeNull();
    Http::assertNothingSent();

    $order = $this->service->declareReportAuthorization($order, $actor, ReportAuthorizationEvidence::whatsappButton('wamid.btn', "woa:yes:{$order->id}:573001112233"), '573001112233');
    $report = app(\App\Services\Workshop\WorkOrderReportService::class)->request($order, $actor);

    // Ningún mensaje de confirmación al propietario: solo el informe.
    expect($report->ok())->toBeTrue()
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT);
    Http::assertSentCount(1);
});

it('la autorización es una DECLARACIÓN del taller con evidencia, separada de los consentimientos del cliente', function () {
    $result = $this->service->register(
        WorkOrderActor::whatsapp($this->mechanicA, 'draft:ev'),
        orderInput(['customer_phone' => '573001112233']),
        ReportAuthorizationEvidence::whatsappButton('wamid.btn', 'wod:send:1:1'),
    );

    $declaration = WorkOrderReportAuthorization::sole();

    expect($declaration->only(['work_order_id', 'store_id', 'customer_phone', 'declared_by_store_manager_id', 'declared_by_user_id', 'channel', 'evidence_type']))->toBe([
        'work_order_id' => $result->order->id,
        'store_id' => $this->storeA->id,
        'customer_phone' => '573001112233',
        'declared_by_store_manager_id' => $this->mechanicA->id,
        'declared_by_user_id' => null,
        'channel' => WorkOrder::SOURCE_WHATSAPP,
        'evidence_type' => WorkOrderReportAuthorization::EVIDENCE_WHATSAPP_BUTTON,
    ])
        ->and($declaration->evidence_reference)->toBe('wamid.btn wod:send:1:1')
        ->and($declaration->statement)->toBe(WorkOrderReportAuthorization::STATEMENT)
        ->and($declaration->declared_at)->not->toBeNull()
        ->and($result->order->fresh()->report_authorization_id)->toBe($declaration->id)
        // No se presenta como consentimiento otorgado por el cliente.
        ->and(ContactConsent::count())->toBe(0)
        ->and(app(\App\Services\Identity\ConsentService::class)->hasConsent('573001112233', ContactConsent::PURPOSE_COMMERCIAL))->toBeFalse();

    // Solo inserción: la evidencia no se edita ni se borra.
    expect(fn () => $declaration->update(['customer_phone' => '573009999999']))->toThrow(LogicException::class)
        ->and(fn () => $declaration->delete())->toThrow(LogicException::class);
});

it('con teléfono pero sin autorización declarada guarda la orden y deja el informe pendiente', function () {
    $result = $this->service->register(WorkOrderActor::whatsapp($this->mechanicA), orderInput(['customer_phone' => '573001112233']));

    expect($result->report)->toBeNull()
        ->and($result->order->report_status)->toBe(WorkOrder::REPORT_PENDING)
        ->and(ContactConsent::count())->toBe(0);
    Http::assertNothingSent();
});

it('agregar o corregir el teléfono no duplica la orden, deja revisión y exige nueva declaración', function () {
    $order = $this->service->register(WorkOrderActor::whatsapp($this->mechanicA), orderInput())->order;
    $actor = WorkOrderActor::whatsapp($this->mechanicA);

    $order = $this->service->updateCustomer($order, $actor, ['customer_phone' => '573001112233', 'customer_name' => 'Ana'], ReportAuthorizationEvidence::panelAction('test'));
    $firstDeclaration = $order->report_authorization_id;

    $order = $this->service->updateCustomer($order, $actor, ['customer_phone' => '573004445566']);

    expect(WorkOrder::count())->toBe(1)
        ->and($firstDeclaration)->not->toBeNull()
        ->and($order->customer_phone)->toBe('573004445566')
        ->and($order->customer_name)->toBe('Ana')
        ->and($order->report_authorization_id)->toBeNull()
        ->and($order->report_status)->toBe(WorkOrder::REPORT_PENDING)
        ->and(app(\App\Services\Workshop\WorkOrderReportService::class)->isAuthorized($order))->toBeFalse()
        ->and($order->revision)->toBe(2)
        ->and($order->revisions()->reorder('revision')->get()->map(fn ($r) => array_keys($r->changes))->all())
        ->toBe([['customer_phone', 'customer_name'], ['customer_phone']]);
});

it('un taller no puede modificar la orden de otro', function () {
    $order = $this->service->register(WorkOrderActor::whatsapp($this->mechanicA), orderInput())->order;

    expect(fn () => $this->service->updateCustomer($order, WorkOrderActor::whatsapp($this->mechanicB), ['customer_phone' => '573009999999']))
        ->toThrow(WorkOrderException::class);

    expect($order->fresh()->customer_phone)->toBeNull();
});

it('un cambio de propietario declarado cierra el periodo anterior sin sobrescribirlo ni tocar las órdenes', function () {
    $first = $this->service->register(WorkOrderActor::whatsapp($this->mechanicA), orderInput(['customer_phone' => '573001112233']))->order;
    $this->travel(1)->days();
    $this->service->register(WorkOrderActor::whatsapp($this->mechanicB), orderInput(['customer_phone' => '573004445566']));

    $periods = VehicleOwner::orderBy('id')->get();

    expect($periods)->toHaveCount(2)
        ->and($periods[0]->contact->phone)->toBe('573001112233')
        ->and($periods[0]->ended_at)->not->toBeNull()
        ->and($periods[1]->contact->phone)->toBe('573004445566')
        ->and($periods[1]->ended_at)->toBeNull()
        ->and($periods[1]->declared_by_store_id)->toBe($this->storeB->id)
        // La orden anterior conserva su cliente.
        ->and($first->fresh()->customer_phone)->toBe('573001112233');
});
