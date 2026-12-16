<?php

namespace App\Filament\Resources\WorkOrders;

use App\Models\WorkOrder;
use App\Models\WorkOrderReportDelivery;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderException;
use App\Services\Workshop\WorkOrderReportService;
use App\Support\Phone;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Acciones del informe en el panel (mismos permisos que antes: las del
 * recurso de órdenes). Cada apertura del modal genera una clave de
 * idempotencia nueva: confirmar dos veces el mismo modal no crea dos
 * entregas, y cada reenvío deliberado posterior abre un modal nuevo.
 */
class WorkOrderPanelActions
{
    /**
     * «Corregir orden» (WorkOrderService::correct): una orden abierta, con
     * los permisos del recurso; una finalizada, solo el superadministrador.
     * El backend vuelve a exigirlo con la orden bloqueada.
     */
    public static function canCorrect(WorkOrder $record): bool
    {
        return $record->isOpen() || (bool) Auth::user()?->is_super_admin;
    }

    /** «Enviar informe»: primer envío o reintento tras un fallo definitivo. */
    public static function sendReport(): Action
    {
        return Action::make('send_report')
            ->label('Enviar informe')
            ->icon('heroicon-m-paper-airplane')
            ->requiresConfirmation()
            ->schema([Hidden::make('request_key')->default(fn () => 'panel:' . Str::uuid())])
            ->visible(fn (WorkOrder $record) => $record->isFinalized() && in_array($record->report_status, [WorkOrder::REPORT_PENDING, WorkOrder::REPORT_FAILED], true))
            ->action(fn (WorkOrder $record, array $data) => self::run($record, WorkOrderReportService::MODE_SEND, $data['request_key'] ?? null));
    }

    /**
     * «Reenviar informe» de la revisión vigente ya entregada, o «Enviar de
     * todos modos» tras un resultado desconocido (pasada la espera; queda
     * registrada la advertencia en la entrega).
     */
    public static function resendReport(): Action
    {
        return Action::make('resend_report')
            ->label(fn (WorkOrder $record) => $record->report_status === WorkOrder::REPORT_UNKNOWN ? 'Enviar de todos modos' : 'Reenviar informe')
            ->icon('heroicon-m-arrow-path')
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(fn (WorkOrder $record) => self::resendDescription($record))
            ->schema([Hidden::make('request_key')->default(fn () => 'panel:' . Str::uuid())])
            ->visible(fn (WorkOrder $record) => $record->isFinalized() && in_array($record->report_status, [WorkOrder::REPORT_SENT, WorkOrder::REPORT_UNKNOWN], true))
            ->action(fn (WorkOrder $record, array $data) => self::run($record, WorkOrderReportService::MODE_RESEND, $data['request_key'] ?? null, $record->revision));
    }

    /**
     * «Finalizar orden»: acción explícita sobre una orden abierta, con la
     * revisión mostrada (si cambió, se rechaza). No envía el informe.
     */
    public static function finalize(): Action
    {
        return Action::make('finalize_order')
            ->label('Finalizar orden')
            ->icon('heroicon-m-check-badge')
            ->color('success')
            ->requiresConfirmation()
            ->modalDescription('La orden quedará finalizada y ya no admitirá cambios ordinarios. El informe no se envía automáticamente.')
            ->schema(fn (WorkOrder $record) => [Hidden::make('revision')->default($record->revision)])
            ->visible(fn (WorkOrder $record) => $record->isOpen())
            ->action(function (WorkOrder $record, array $data) {
                try {
                    $result = app(\App\Services\Workshop\WorkOrderService::class)->finalize($record, WorkOrderActor::panel($record->store, Auth::user()), isset($data['revision']) ? (int) $data['revision'] : null);
                } catch (WorkOrderException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title($result->alreadyFinalized ? "La orden #{$record->id} ya estaba finalizada" : "Orden #{$record->id} finalizada")
                    ->success()
                    ->send();
            });
    }

    private static function resendDescription(WorkOrder $record): string
    {
        $masked = '***' . substr(Phone::reportRecipient((string) $record->customer_phone), -4);

        return $record->report_status === WorkOrder::REPORT_UNKNOWN
            ? "No sabemos si el cliente recibió el informe enviado a {$masked}: puede que ya lo tenga y enviarlo otra vez lo duplicaría. Solo se permite pasados " . WorkOrderReportService::RESEND_UNKNOWN_AFTER_MINUTES . ' minutos del intento.'
            : "Se enviará otra vez el informe de la versión {$record->revision} a {$masked}. Las entregas anteriores se conservan.";
    }

    private static function run(WorkOrder $record, string $mode, ?string $requestKey, ?int $expectedRevision = null): void
    {
        try {
            $result = app(WorkOrderReportService::class)->request($record, WorkOrderActor::panel($record->store, Auth::user()), $mode, $requestKey, $expectedRevision);
        } catch (WorkOrderException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()
            ->title($result->ok() ? 'Informe solicitado' : 'No se envió el informe')
            ->body($result->message())
            ->status($result->ok() ? 'success' : 'warning')
            ->send();
    }

    /** Color de un estado de entrega en el historial. */
    public static function deliveryColor(string $state): string
    {
        return match ($state) {
            WorkOrderReportDelivery::FAILED => 'danger',
            WorkOrderReportDelivery::UNKNOWN => 'warning',
            WorkOrderReportDelivery::QUEUED => 'info',
            default => 'success',
        };
    }
}
