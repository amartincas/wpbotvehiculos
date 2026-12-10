<?php

namespace App\Filament\Resources\WorkOrders\Schemas;

use App\Models\WorkOrder;
use App\Models\WorkOrderReportDelivery;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class WorkOrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make('Orden')->columns(3)->columnSpanFull()->schema([
                TextEntry::make('id')->label('N.º'),
                TextEntry::make('store.name')->label('Taller'),
                TextEntry::make('service_date')->label('Fecha')->date('Y-m-d'),
                TextEntry::make('vehicle.plate')->label('Placa'),
                TextEntry::make('vehicle_description')->label('Vehículo')->state(fn (WorkOrder $record) => $record->vehicle->description() ?: '—'),
                TextEntry::make('mileage')->label('Kilometraje')->numeric(thousandsSeparator: '.')->placeholder('—'),
                TextEntry::make('customer_name')->label('Cliente')->placeholder('—'),
                TextEntry::make('customer_phone')->label('WhatsApp')->placeholder('Sin teléfono'),
                TextEntry::make('report_status')->label('Estado del informe')->badge()
                    ->formatStateUsing(fn (string $state) => WorkOrder::REPORT_STATUSES[$state] ?? $state),
                TextEntry::make('report_authorization')->label('Autorización del informe')
                    ->state(fn (WorkOrder $record) => app(\App\Services\Workshop\WorkOrderReportService::class)->authorizationProblem($record) ?? 'Declarada por el taller para este número'),
                TextEntry::make('revision')->label('Correcciones')->state(fn (WorkOrder $record) => $record->revision ?: 'Ninguna'),
            ]),
            Section::make('Trabajos')->columnSpanFull()->schema([
                RepeatableEntry::make('items')->hiddenLabel()->columns(3)->schema([
                    TextEntry::make('description')->label('Descripción')->columnSpan(2),
                    TextEntry::make('cost')->label('Costo')->money('COP', locale: 'es_CO')->placeholder('—'),
                ]),
                TextEntry::make('total')->label('Total')->state(fn (WorkOrder $record) => $record->total())->money('COP', locale: 'es_CO')->placeholder('—'),
                TextEntry::make('notes')->label('Observaciones')->placeholder('—'),
                TextEntry::make('next_service')->label('Próximo mantenimiento')
                    ->state(fn (WorkOrder $record) => trim(implode(' / ', array_filter([
                        $record->next_service_date?->format('Y-m-d'),
                        $record->next_service_mileage !== null ? number_format($record->next_service_mileage, 0, ',', '.') . ' km' : null,
                    ]))) ?: '—'),
            ]),
            Section::make('Declaraciones de autorización (del taller, no del cliente)')->columnSpanFull()->collapsed()->schema([
                RepeatableEntry::make('reportAuthorizations')->hiddenLabel()->columns(4)->placeholder('Sin declaraciones.')->schema([
                    TextEntry::make('declared_at')->label('Fecha')->dateTime('Y-m-d H:i'),
                    TextEntry::make('customer_phone')->label('Número'),
                    TextEntry::make('declarant')->label('Declarante')
                        ->state(fn ($record) => $record->declared_by_user_id ? 'Usuario #' . $record->declared_by_user_id . ' (panel)' : 'Mecánico #' . $record->declared_by_store_manager_id . ' (WhatsApp)'),
                    TextEntry::make('evidence_type')->label('Evidencia')
                        ->formatStateUsing(fn (string $state) => $state === \App\Models\WorkOrderReportAuthorization::EVIDENCE_WHATSAPP_BUTTON ? 'Botón de WhatsApp' : 'Acción en el panel'),
                ]),
            ]),
            Section::make('Historial de correcciones')->columnSpanFull()->collapsed()->schema([
                RepeatableEntry::make('revisions')->hiddenLabel()->columns(4)->placeholder('Sin correcciones.')->schema([
                    TextEntry::make('revision')->label('Revisión'),
                    TextEntry::make('created_at')->label('Fecha')->dateTime('Y-m-d H:i'),
                    TextEntry::make('author')->label('Quién')
                        ->state(fn ($record) => $record->changed_by_user_id ? 'Usuario #' . $record->changed_by_user_id . ' (panel)' : 'Mecánico #' . $record->changed_by_store_manager_id . ' (WhatsApp)'),
                    TextEntry::make('changes')->label('Cambios')
                        ->state(fn ($record) => collect($record->changes)->map(fn ($c, $field) => $field . ': ' . json_encode($c['from'], JSON_UNESCAPED_UNICODE) . ' → ' . json_encode($c['to'], JSON_UNESCAPED_UNICODE))->implode("\n"))
                        ->extraAttributes(['class' => 'whitespace-pre-line']),
                ]),
            ]),
            Section::make('Envíos del informe')->columnSpanFull()->schema([
                RepeatableEntry::make('reportDeliveries')->hiddenLabel()->columns(6)->placeholder('Sin intentos de envío.')->schema([
                    TextEntry::make('created_at')->label('Solicitado')->dateTime('Y-m-d H:i'),
                    TextEntry::make('recipient_phone')->label('Destinatario'),
                    TextEntry::make('order_revision')->label('Versión de la orden'),
                    TextEntry::make('channel')->label('Canal')
                        ->formatStateUsing(fn (string $state) => $state === WorkOrderReportDelivery::CHANNEL_TEMPLATE ? 'Plantilla' : 'Texto'),
                    TextEntry::make('status')->label('Estado')->badge()
                        ->color(fn (string $state) => $state === WorkOrderReportDelivery::FAILED ? 'danger' : 'success'),
                    TextEntry::make('error')->label('Resultado')->placeholder('—'),
                ]),
            ]),
        ]);
    }
}
