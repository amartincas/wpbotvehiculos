<?php

namespace App\Filament\Resources\WorkOrders\Tables;

use App\Filament\Resources\WorkOrders\WorkOrderPanelActions;
use App\Models\WorkOrder;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class WorkOrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['vehicle', 'store'])->withCount('items'))
            ->defaultSort('service_date', 'desc')
            ->columns([
                TextColumn::make('id')->label('N.º')->sortable(),
                TextColumn::make('service_date')->label('Fecha')->date('Y-m-d')->sortable(),
                TextColumn::make('vehicle.plate')->label('Placa')->searchable(),
                TextColumn::make('customer_name')->label('Cliente')->searchable()->placeholder('—'),
                TextColumn::make('customer_phone')->label('WhatsApp')->searchable()->placeholder('Sin teléfono'),
                TextColumn::make('items_count')->label('Trabajos'),
                TextColumn::make('status')->label('Orden')->badge()
                    ->formatStateUsing(fn (string $state) => WorkOrder::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => $state === WorkOrder::STATUS_OPEN ? 'warning' : 'success'),
                TextColumn::make('report_status')->label('Informe')->badge()
                    ->formatStateUsing(fn (string $state) => WorkOrder::REPORT_STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        WorkOrder::REPORT_SENT => 'success',
                        WorkOrder::REPORT_FAILED => 'danger',
                        WorkOrder::REPORT_SENDING => 'info',
                        WorkOrder::REPORT_UNKNOWN => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('store.name')->label('Taller')->visible(fn () => (bool) Auth::user()?->is_super_admin),
            ])
            ->filters([
                SelectFilter::make('status')->label('Orden')->options(WorkOrder::STATUSES),
                SelectFilter::make('report_status')->label('Informe')->options(WorkOrder::REPORT_STATUSES),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()->label('Cliente')
                    ->visible(fn (WorkOrder $record) => WorkOrderPanelActions::canCorrect($record)),
                WorkOrderPanelActions::sendReport(),
                WorkOrderPanelActions::resendReport(),
            ]);
    }
}
