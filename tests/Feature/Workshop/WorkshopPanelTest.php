<?php

/*
 * Panel del taller: proponer y aprobar órdenes, corregirlas, consultar sus vehículos, clientes y
 * órdenes, enviar el informe después. Aislamiento entre talleres.
 */

use App\Filament\Resources\CustomerResource;
use App\Filament\Resources\Shared\WorkOrdersRelationManager;
use App\Filament\Resources\VehicleResource;
use App\Filament\Resources\WorkOrderResource;
use App\Filament\Resources\WorkOrders\Pages\CreateWorkOrder;
use App\Filament\Resources\WorkOrders\Pages\EditWorkOrder;
use App\Filament\Resources\WorkOrders\Pages\ListWorkOrders;
use App\Filament\Resources\WorkOrders\Pages\ReviewWorkOrderDraft;
use App\Filament\Resources\Vehicles\Pages\ListVehicles;
use App\Filament\Resources\Vehicles\Pages\ViewVehicle;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;
use App\Models\WorkOrderReportAuthorization;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.panel.' . uniqid('', true)]]])]);
    approvedReportTemplate();

    $this->storeA = Store::factory()->subscribed()->create(['name' => 'Taller A']);
    $this->storeB = Store::factory()->subscribed()->create(['name' => 'Taller B']);
    $service = app(WorkOrderService::class);
    $mechanicB = StoreManager::create(['store_id' => $this->storeB->id, 'phone' => '573102222222', 'name' => 'B']);

    // Taller B atendió el mismo vehículo y a su propio cliente.
    $this->orderB = $service->register(WorkOrderActor::whatsapp($mechanicB), [
        'plate' => 'ABC123', 'services' => [['description' => 'Trabajo de B']], 'customer_phone' => '573007777777',
    ])->order;
    $this->onlyB = $service->register(WorkOrderActor::whatsapp($mechanicB), ['plate' => 'BBB222', 'services' => [['description' => 'Solo B']]])->order;

    $this->userA = User::factory()->create(['store_id' => $this->storeA->id]);
    $this->actingAs($this->userA);
});

function createOrderInPanel(array $data): \Livewire\Features\SupportTesting\Testable
{
    $undo = Repeater::fake();
    $component = Livewire::test(CreateWorkOrder::class)->fillForm($data)->call('create');
    $undo();

    return $component;
}

it('el panel interno crea una propuesta, muestra la vista previa y aprobar solo registra la orden (sin declaración ni envío)', function () {
    createOrderInPanel([
        'plate' => 'abc 123',
        'service_date' => storeToday($this->storeA)->toDateString(),
        'mileage' => 90000,
        'services' => [['description' => 'Cambio de aceite', 'cost' => 85000]],
        'customer_phone' => '573001112233',
    ])->assertHasNoFormErrors();

    // Todavía no hay orden: solo la propuesta.
    $draft = WorkOrderDraft::sole();
    expect(WorkOrder::count())->toBe(0)
        ->and($draft->only(['store_id', 'user_id', 'status', 'version']))->toBe(['store_id' => $this->storeA->id, 'user_id' => $this->userA->id, 'status' => 'proposed', 'version' => 1]);

    Livewire::test(ReviewWorkOrderDraft::class, ['draft' => $draft->id])
        ->assertSee('ABC123')->assertSee('Cambio de aceite: $85.000')
        ->assertActionDoesNotExist('approve_send')
        ->callAction('approve');

    $order = WorkOrder::where('store_id', $this->storeA->id)->sole();

    expect($order->vehicle->plate)->toBe('ABC123')
        ->and($order->source)->toBe(WorkOrder::SOURCE_PANEL)
        ->and($order->created_by_user_id)->toBe($this->userA->id)
        ->and($order->items->pluck('description')->all())->toBe(['Cambio de aceite'])
        ->and($order->report_status)->toBe(WorkOrder::REPORT_PENDING)
        ->and($order->report_authorization_id)->toBeNull()
        ->and(WorkOrderReportAuthorization::count())->toBe(0)
        ->and($order->reportDeliveries()->count())->toBe(0)
        ->and(ContactConsent::count())->toBe(0)
        // El vehículo global es el mismo que atendió B.
        ->and(Vehicle::where('plate', 'ABC123')->count())->toBe(1);
});

it('un usuario de taller no puede proponer ni registrar en otro taller manipulando el formulario', function () {
    createOrderInPanel([
        'store_id' => $this->storeB->id,
        'plate' => 'CCC333',
        'service_date' => storeToday($this->storeA)->toDateString(),
        'services' => [['description' => 'x']],
    ]);

    expect(WorkOrderDraft::withoutGlobalScope('store')->sole()->store_id)->toBe($this->storeA->id)
        ->and(WorkOrder::withoutGlobalScope('store')->where('store_id', $this->storeB->id)->count())->toBe(2)
        ->and(WorkOrder::withoutGlobalScope('store')->where('store_id', $this->storeA->id)->count())->toBe(0);
});

it('el taller consulta sus órdenes, vehículos y clientes, y no los de otro taller', function () {
    $own = app(WorkOrderService::class)->register(WorkOrderActor::panel($this->storeA, $this->userA), [
        'plate' => 'ABC123', 'services' => [['description' => 'Trabajo de A']], 'customer_phone' => '573001112233',
    ])->order;

    Livewire::test(ListWorkOrders::class)
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$this->orderB, $this->onlyB]);

    $shared = Vehicle::where('plate', 'ABC123')->sole();
    Livewire::test(ListVehicles::class)
        ->assertCanSeeTableRecords([$shared])
        ->assertCanNotSeeTableRecords([Vehicle::where('plate', 'BBB222')->sole()]);

    // En el vehículo compartido solo aparecen las órdenes del taller A.
    Livewire::test(WorkOrdersRelationManager::class, ['ownerRecord' => $shared, 'pageClass' => ViewVehicle::class])
        ->assertCanSeeTableRecords([$own])
        ->assertCanNotSeeTableRecords([$this->orderB]);

    Livewire::test(ListCustomers::class)
        ->assertCanSeeTableRecords([Contact::where('phone', '573001112233')->sole()])
        ->assertCanNotSeeTableRecords([Contact::where('phone', '573007777777')->sole()]);
});

it('no puede abrir órdenes, vehículos ni clientes de otro taller por URL', function () {
    // Panel solo interno: un usuario de taller no entra (403) ni siquiera a otro taller.
    $this->get(WorkOrderResource::getUrl('view', ['record' => $this->orderB]))->assertForbidden();
    $this->get(WorkOrderResource::getUrl('edit', ['record' => $this->orderB]))->assertForbidden();
    $this->get(VehicleResource::getUrl('view', ['record' => Vehicle::where('plate', 'BBB222')->sole()]))->assertForbidden();
    $this->get(CustomerResource::getUrl('view', ['record' => Contact::where('phone', '573007777777')->sole()]))->assertForbidden();
});

it('agrega el teléfono después y envía el informe con la acción, sin duplicar la orden', function () {
    $order = app(WorkOrderService::class)->register(WorkOrderActor::panel($this->storeA, $this->userA), [
        'plate' => 'DDD444', 'services' => [['description' => 'Alineación']],
    ])->order;

    // Orden abierta: no se ofrece el envío. El teléfono se agrega mientras
    // sigue abierta (una finalizada solo la corrige el superadministrador, I4).
    Livewire::test(ListWorkOrders::class)->assertActionHidden(TestAction::make('send_report')->table($order));

    $undo = Repeater::fake();
    Livewire::test(EditWorkOrder::class, ['record' => $order->getRouteKey()])
        ->fillForm(['customer_phone' => '573001112233', 'customer_name' => 'Ana', 'declare_report_authorization' => true])
        ->call('save')
        ->assertHasNoFormErrors();
    $undo();

    // «Finalizar orden» es la acción explícita.
    Livewire::test(\App\Filament\Resources\WorkOrders\Pages\ViewWorkOrder::class, ['record' => $order->getRouteKey()])
        ->callAction('finalize_order');
    expect($order->fresh()->only(['status', 'finalized_by_user_id']))->toBe(['status' => WorkOrder::STATUS_FINALIZED, 'finalized_by_user_id' => $this->userA->id]);

    expect($order->fresh()->report_status)->toBe(WorkOrder::REPORT_PENDING);

    Livewire::test(ListWorkOrders::class)->callAction(TestAction::make('send_report')->table($order));

    expect(WorkOrder::count())->toBe(1) // aislado: solo las del taller A
        ->and(WorkOrder::withoutGlobalScope('store')->count())->toBe(3)
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT)
        ->and($order->reportDeliveries()->sole()->requested_via)->toBe('panel');
});

it('«Reenviar informe» crea una entrega nueva y conserva la anterior; solo se ofrece si ya se envió', function () {
    $order = app(WorkOrderService::class)->register(WorkOrderActor::panel($this->storeA, $this->userA), [
        'plate' => 'EEE555', 'services' => [['description' => 'Frenos']], 'customer_phone' => '573001112233',
    ], \App\Services\Workshop\ReportAuthorizationEvidence::panelAction('test'))->order;
    $order = finalizeOrder($order);

    Livewire::test(ListWorkOrders::class)
        ->assertActionHidden(TestAction::make('resend_report')->table($order))
        ->callAction(TestAction::make('send_report')->table($order));

    Livewire::test(ListWorkOrders::class)
        ->assertActionHidden(TestAction::make('send_report')->table($order->fresh()))
        ->callAction(TestAction::make('resend_report')->table($order->fresh()));

    $deliveries = $order->reportDeliveries()->reorder('id')->get();

    expect($deliveries->pluck('kind')->all())->toBe(['first', 'resend'])
        ->and($deliveries->pluck('status')->all())->toBe(['sent', 'sent'])
        ->and($deliveries->pluck('requested_by_user_id')->unique()->all())->toBe([$this->userA->id])
        ->and($deliveries->pluck('request_key')->filter()->unique()->count())->toBe(2)
        ->and($order->fresh()->report_status)->toBe(WorkOrder::REPORT_SENT);
});

it('las órdenes no se pueden borrar desde el panel', function () {
    expect(WorkOrderResource::canDelete($this->orderB))->toBeFalse()
        ->and(VehicleResource::canCreate())->toBeFalse()
        ->and(CustomerResource::canCreate())->toBeFalse();
});

it('panel: si la propuesta cambió después de la vista previa abierta, la aprobación se rechaza hasta revisar la nueva versión', function () {
    createOrderInPanel(['plate' => 'EEE555', 'service_date' => storeToday($this->storeA)->toDateString(), 'services' => [['description' => 'Aceite']]]);
    $draft = WorkOrderDraft::sole();

    $review = Livewire::test(ReviewWorkOrderDraft::class, ['draft' => $draft->id]);

    // Otra pestaña corrige la propuesta (versión 2).
    $undo = Repeater::fake();
    Livewire::withQueryParams(['draft' => $draft->id])->test(CreateWorkOrder::class)
        ->fillForm(['services' => [['description' => 'Aceite sintético']]])
        ->call('create');
    $undo();

    $review->callAction('approve');
    expect(WorkOrder::count())->toBe(0)->and($draft->fresh()->version)->toBe(2);

    // La página ya muestra la versión vigente: ahora sí se aprueba.
    $review->assertSee('Aceite sintético')->callAction('approve');
    expect(WorkOrder::sole()->items->sole()->description)->toBe('Aceite sintético');
});

it('panel: cancelar la propuesta no crea orden', function () {
    createOrderInPanel(['plate' => 'FFF666', 'service_date' => storeToday($this->storeA)->toDateString(), 'services' => [['description' => 'x']]]);

    Livewire::test(ReviewWorkOrderDraft::class, ['draft' => WorkOrderDraft::sole()->id])->callAction('reject');

    expect(WorkOrder::count())->toBe(0)->and(WorkOrderDraft::sole()->status)->toBe(WorkOrderDraft::REJECTED);
});

it('panel: corregir una orden registrada guarda la revisión, no duplica ni reenvía el informe', function () {
    $order = app(WorkOrderService::class)->register(WorkOrderActor::panel($this->storeA, $this->userA), [
        'plate' => 'GGG777', 'mileage' => 1000, 'services' => [['description' => 'Alineación', 'cost' => 50000]],
    ])->order;

    $undo = Repeater::fake();
    Livewire::test(EditWorkOrder::class, ['record' => $order->getRouteKey()])
        ->assertSchemaStateSet(['plate' => 'GGG777', 'mileage' => 1000])
        ->fillForm(['plate' => 'GGG778', 'mileage' => 1500, 'services' => [['description' => 'Alineación y balanceo', 'cost' => 60000]]])
        ->call('save')
        ->assertHasNoFormErrors();
    $undo();

    $order->refresh();
    $revision = $order->revisions()->sole();
    expect($order->vehicle->plate)->toBe('GGG778')
        ->and($order->items->sole()->description)->toBe('Alineación y balanceo')
        ->and(array_keys($revision->changes))->toBe(['plate', 'services', 'mileage'])
        ->and($revision->changed_by_user_id)->toBe($this->userA->id)
        ->and(WorkOrder::count())->toBe(1)
        ->and($order->reportDeliveries()->count())->toBe(0);
});
