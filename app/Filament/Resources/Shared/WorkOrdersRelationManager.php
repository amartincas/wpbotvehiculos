<?php

namespace App\Filament\Resources\Shared;

use App\Filament\Resources\WorkOrderResource;
use App\Models\WorkOrder;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * Órdenes de un vehículo o de un cliente. Solo lectura; BelongsToStore
 * limita a las órdenes del taller del usuario (las de otros talleres no
 * aparecen).
 */
class WorkOrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'workOrders';

    protected static ?string $title = 'Órdenes de trabajo';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['vehicle', 'store']))
            ->defaultSort('service_date', 'desc')
            ->columns([
                TextColumn::make('id')->label('N.º'),
                TextColumn::make('service_date')->label('Fecha')->date('Y-m-d'),
                TextColumn::make('vehicle.plate')->label('Placa'),
                TextColumn::make('customer_name')->label('Cliente')->placeholder('—'),
                TextColumn::make('mileage')->label('Km')->numeric(thousandsSeparator: '.')->placeholder('—'),
                TextColumn::make('report_status')->label('Informe')->badge()
                    ->formatStateUsing(fn (string $state) => WorkOrder::REPORT_STATUSES[$state] ?? $state),
                TextColumn::make('store.name')->label('Taller')->visible(fn () => (bool) Auth::user()?->is_super_admin),
            ])
            ->recordActions([
                Action::make('open')->label('Ver')->url(fn (WorkOrder $record) => WorkOrderResource::getUrl('view', ['record' => $record])),
            ]);
    }
}
