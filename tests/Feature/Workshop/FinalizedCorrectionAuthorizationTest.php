<?php

/*
 * I4 — La corrección (WorkOrderService::correct) de una orden FINALIZADA es
 * exclusiva del superadministrador: en el panel no se ofrece, la página no
 * abre ni guarda (también por URL o llamando a save()), y el servicio lo
 * vuelve a exigir con la orden bloqueada. Una orden abierta sigue
 * corrigiéndose con los permisos existentes; la auditoría se conserva.
 */

use App\Filament\Resources\WorkOrderResource;
use App\Filament\Resources\WorkOrders\Pages\EditWorkOrder;
use App\Filament\Resources\WorkOrders\Pages\ListWorkOrders;
use App\Filament\Resources\WorkOrders\Pages\ViewWorkOrder;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderRevision;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderException;
use App\Services\Workshop\WorkOrderService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.fc.' . uniqid('', true)]]])]);

    $this->store = Store::factory()->subscribed()->create(['name' => 'Taller A']);
    $this->user = User::factory()->create(['store_id' => $this->store->id]);
    $this->admin = User::factory()->create(['is_super_admin' => true]);
    $this->orders = app(WorkOrderService::class);

    $this->open = $this->orders->register(WorkOrderActor::panel($this->store, $this->user), [
        'plate' => 'OPN111', 'mileage' => 1000, 'services' => [['description' => 'Aceite', 'cost' => 80000]],
    ])->order;
    $this->finalized = finalizeOrder($this->orders->register(WorkOrderActor::panel($this->store, $this->user)->withReference('ref-fin'), [
        'plate' => 'FIN222', 'mileage' => 2000, 'services' => [['description' => 'Frenos', 'cost' => 50000]],
    ])->order);

    $this->actingAs($this->user);
});

function fcState(WorkOrder $order): array
{
    $order = $order->fresh(['items', 'vehicle']);

    return [$order->revision, $order->vehicle->plate, $order->mileage, $order->items->pluck('description')->all(), $order->status];
}

it('usuario ordinario: la corrección de una orden finalizada no se ofrece en la vista ni en la tabla; la de una abierta sí', function () {
    Livewire::test(ViewWorkOrder::class, ['record' => $this->finalized->getRouteKey()])->assertActionHidden('edit');
    Livewire::test(ViewWorkOrder::class, ['record' => $this->open->getRouteKey()])->assertActionVisible('edit');

    Livewire::test(ListWorkOrders::class)
        ->assertActionHidden(TestAction::make('edit')->table($this->finalized))
        ->assertActionVisible(TestAction::make('edit')->table($this->open));
});

it('usuario ordinario: la página de corrección de una orden finalizada responde 403 por URL y en Livewire', function () {
    // Por URL el panel ya es solo del superadministrador (canAccessPanel): 403.
    $this->get(WorkOrderResource::getUrl('edit', ['record' => $this->finalized]))->assertForbidden();

    // Sin el filtro del panel (Livewire directo), la propia página lo impide
    // para la finalizada y lo permite para la abierta.
    Livewire::test(EditWorkOrder::class, ['record' => $this->finalized->getRouteKey()])->assertForbidden();
    Livewire::test(EditWorkOrder::class, ['record' => $this->open->getRouteKey()])->assertOk();

    $this->actingAs($this->admin);
    $this->get(WorkOrderResource::getUrl('edit', ['record' => $this->finalized]))->assertOk();
});

it('usuario ordinario: si la orden se finaliza con el formulario ya abierto, guardar se rechaza en el backend sin cambios', function () {
    $undo = Repeater::fake();
    $page = Livewire::test(EditWorkOrder::class, ['record' => $this->open->getRouteKey()]);

    // Otro gestor la finaliza mientras el formulario sigue abierto.
    finalizeOrder($this->open);
    $before = fcState($this->open);
    $revisions = WorkOrderRevision::count();

    $page->fillForm(['plate' => 'XYZ999', 'mileage' => 9999, 'services' => [['description' => 'Cambiado', 'cost' => 1]]])
        ->call('save');
    $undo();

    expect(fcState($this->open))->toBe($before)
        ->and(WorkOrderRevision::count())->toBe($revisions);
});

it('servicio: correct() sobre una orden finalizada es forbidden para un usuario de taller y para un gestor de WhatsApp', function () {
    $manager = StoreManager::create(['store_id' => $this->store->id, 'phone' => '573101111111', 'name' => 'Luis']);
    $before = fcState($this->finalized);

    foreach ([WorkOrderActor::panel($this->store, $this->user), WorkOrderActor::whatsapp($manager)] as $actor) {
        expect(fn () => $this->orders->correct($this->finalized, $actor, ['mileage' => 5]))
            ->toThrow(fn (WorkOrderException $e) => expect($e->errorCode)->toBe('forbidden'));
    }

    expect(fcState($this->finalized))->toBe($before);
});

it('el superadministrador conserva la corrección de órdenes finalizadas, con revisión auditada y sin reabrir la orden', function () {
    $this->actingAs($this->admin);

    Livewire::test(ViewWorkOrder::class, ['record' => $this->finalized->getRouteKey()])->assertActionVisible('edit');

    $undo = Repeater::fake();
    Livewire::test(EditWorkOrder::class, ['record' => $this->finalized->getRouteKey()])
        ->fillForm(['mileage' => 2500, 'services' => [['description' => 'Frenos delanteros', 'cost' => 55000]]])
        ->call('save')
        ->assertHasNoFormErrors();
    $undo();

    $order = $this->finalized->fresh(['items']);
    $revision = $order->revisions()->latest('revision')->first();

    expect($order->status)->toBe(WorkOrder::STATUS_FINALIZED)
        ->and($order->mileage)->toBe(2500)
        ->and($order->items->sole()->description)->toBe('Frenos delanteros')
        ->and($revision->changed_by_user_id)->toBe($this->admin->id)
        ->and($revision->channel)->toBe('panel')
        ->and(array_keys($revision->changes))->toBe(['services', 'mileage']);
});

it('una orden abierta se sigue corrigiendo por un usuario de taller, con su revisión', function () {
    $undo = Repeater::fake();
    Livewire::test(EditWorkOrder::class, ['record' => $this->open->getRouteKey()])
        ->fillForm(['mileage' => 1500])
        ->call('save')
        ->assertHasNoFormErrors();
    $undo();

    expect($this->open->fresh()->mileage)->toBe(1500)
        ->and($this->open->revisions()->sole()->changed_by_user_id)->toBe($this->user->id);
});
