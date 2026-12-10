<?php

namespace App\Filament\Resources\WorkOrders;

use App\Models\WorkOrder;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderException;
use App\Services\Workshop\WorkOrderReportService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

/** Acción "Enviar informe" (también reintento de un envío fallido). */
class WorkOrderPanelActions
{
    public static function sendReport(): Action
    {
        return Action::make('send_report')
            ->label('Enviar informe')
            ->icon('heroicon-m-paper-airplane')
            ->requiresConfirmation()
            ->visible(fn (WorkOrder $record) => $record->report_status !== WorkOrder::REPORT_SENT)
            ->action(function (WorkOrder $record) {
                try {
                    $result = app(WorkOrderReportService::class)->request($record, WorkOrderActor::panel($record->store, Auth::user()));
                } catch (WorkOrderException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title($result->ok() ? 'Informe solicitado' : 'No se envió el informe')
                    ->body($result->message())
                    ->status($result->ok() ? 'success' : 'warning')
                    ->send();
            });
    }
}
