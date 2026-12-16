<?php

namespace App\Filament\Resources\WorkOrders\Pages;

use App\Filament\Resources\WorkOrderResource;
use App\Services\Workshop\ReportAuthorizationEvidence;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderException;
use App\Services\Workshop\WorkOrderService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Corrección de una orden registrada (placa, fecha, trabajos, kilometraje,
 * cliente…). Queda una revisión con el antes y el después; no se crea otra
 * orden ni se envía el informe.
 */
class EditWorkOrder extends EditRecord
{
    protected static string $resource = WorkOrderResource::class;

    /**
     * Además de los permisos del recurso: una orden finalizada solo la corrige
     * el superadministrador (también si se entra por URL o se llama a save()
     * directamente; correct() lo vuelve a exigir con la orden bloqueada).
     */
    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();

        abort_unless(\App\Filament\Resources\WorkOrders\WorkOrderPanelActions::canCorrect($this->getRecord()), 403);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return app(WorkOrderService::class)->currentData($this->getRecord()) + ['declare_report_authorization' => false];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        foreach (['service_date', 'next_service_date'] as $field) {
            if (filled($data[$field] ?? null)) {
                $data[$field] = Carbon::parse($data[$field])->toDateString();
            }
        }

        $declaration = !empty($data['declare_report_authorization'])
            ? ReportAuthorizationEvidence::panelAction("order:{$record->id}:edit")
            : null;
        unset($data['declare_report_authorization']);

        try {
            $order = app(WorkOrderService::class)->correct($record, WorkOrderActor::panel($record->store, Auth::user()), $data, $declaration);
        } catch (WorkOrderException $e) {
            Notification::make()->title($e->getMessage())->body(implode("\n", $e->errors))->danger()->send();
            $this->halt();
        }

        Notification::make()->title('Orden actualizada')->body('El informe no se reenvía automáticamente; usa «Enviar informe» si corresponde.')->info()->send();

        return $order;
    }

    protected function getSavedNotification(): ?Notification
    {
        return null;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
