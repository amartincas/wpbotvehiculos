<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Shared\WorkOrdersRelationManager;
use App\Filament\Resources\Vehicles\Pages\ListVehicles;
use App\Filament\Resources\Vehicles\Pages\ViewVehicle;
use App\Models\Vehicle;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Vehículos del taller: los que tienen órdenes registradas por él (el
 * vehículo es global, pero un taller solo lo ve si lo atendió). Solo
 * lectura: se registran a través de las órdenes.
 */
class VehicleResource extends Resource
{
    protected static ?string $model = Vehicle::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::Truck;

    protected static ?string $navigationLabel = 'Vehículos';

    protected static ?string $modelLabel = 'vehículo';

    protected static string|\UnitEnum|null $navigationGroup = 'Taller';

    protected static ?int $navigationSort = 2;

    /** whereHas aplica el aislamiento de WorkOrder: solo vehículos con órdenes del taller. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereHas('workOrders')->withCount('workOrders');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(4)->components([
            TextEntry::make('plate')->label('Placa'),
            TextEntry::make('brand')->label('Marca')->placeholder('—'),
            TextEntry::make('model')->label('Modelo')->placeholder('—'),
            TextEntry::make('year')->label('Año')->placeholder('—'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('plate')
            ->columns([
                TextColumn::make('plate')->label('Placa')->searchable()->sortable(),
                TextColumn::make('brand')->label('Marca')->placeholder('—'),
                TextColumn::make('model')->label('Modelo')->placeholder('—'),
                TextColumn::make('year')->label('Año')->placeholder('—'),
                TextColumn::make('work_orders_count')->label('Órdenes')->sortable(),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function getRelations(): array
    {
        return [WorkOrdersRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVehicles::route('/'),
            'view' => ViewVehicle::route('/{record}'),
        ];
    }
}
