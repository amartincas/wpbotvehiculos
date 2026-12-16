<?php

namespace App\Filament\Resources\WorkOrders\Pages;

use App\Filament\Resources\WorkOrderResource;
use App\Models\Store;
use App\Models\WorkOrderDraft;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * El formulario NO crea la orden: guarda una propuesta (borrador) y lleva a
 * la vista previa, donde el usuario la aprueba explícitamente. Con
 * ?draft={id} el formulario corrige esa propuesta (nueva versión).
 */
class CreateWorkOrder extends CreateRecord
{
    protected static string $resource = WorkOrderResource::class;

    protected static bool $canCreateAnother = false;

    public ?int $draftId = null;

    public function mount(): void
    {
        parent::mount();

        if ($id = request()->integer('draft')) {
            $draft = WorkOrderDraft::query()->opening()->findOrFail($id);
            abort_unless($draft->isActive(), 404);

            $this->draftId = $draft->id;
            $this->form->fill([...$draft->data, 'store_id' => $draft->store_id]);
        }
    }

    public function create(bool $another = false): void
    {
        $this->authorizeAccess();

        $data = $this->form->getState();
        $user = Auth::user();
        $draft = $this->draftId ? WorkOrderDraft::query()->opening()->find($this->draftId) : null;
        // Un usuario de taller siempre propone en SU taller (el campo no se le muestra).
        $store = $draft?->store ?? ($user->is_super_admin ? Store::findOrFail($data['store_id'] ?? 0) : $user->store);

        foreach (['service_date', 'next_service_date'] as $field) {
            if (filled($data[$field] ?? null)) {
                $data[$field] = Carbon::parse($data[$field])->toDateString();
            }
        }

        try {
            $actor = WorkOrderActor::panel($store, $user);
            $service = app(WorkOrderDraftService::class);
            $proposal = $draft ? $service->revise($draft, $draft->version, $actor, $data) : $service->propose($actor, $data);
        } catch (WorkOrderException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        if (!$proposal->isComplete()) {
            Notification::make()->title('Datos incompletos o inválidos')
                ->body(implode("\n", [...array_map(fn ($m) => "Falta: {$m}", $proposal->missing), ...$proposal->errors]))
                ->danger()->send();

            return;
        }

        $this->redirect(WorkOrderResource::getUrl('review', ['draft' => $proposal->draft->id]));
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Ver vista previa');
    }

    public function getTitle(): string
    {
        return $this->draftId ? 'Corregir propuesta de orden' : 'Nueva orden de trabajo';
    }
}
