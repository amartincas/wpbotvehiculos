<?php

namespace App\Filament\Resources;

use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Shared\WorkOrdersRelationManager;
use App\Models\Contact;
use App\Models\WorkOrder;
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
 * Clientes del taller: contactos que fueron cliente en órdenes del taller,
 * registrados o no. Solo lectura. El nombre mostrado es el último que el
 * propio taller registró (no el de otros talleres).
 */
class CustomerResource extends Resource
{
    protected static ?string $model = Contact::class;

    protected static ?string $slug = 'customers';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::Users;

    protected static ?string $navigationLabel = 'Clientes';

    protected static ?string $modelLabel = 'cliente';

    protected static string|\UnitEnum|null $navigationGroup = 'Taller';

    protected static ?int $navigationSort = 3;

    /** whereHas y las subconsultas aplican el aislamiento de WorkOrder. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereHas('workOrders')
            ->withCount('workOrders')
            ->addSelect(['last_customer_name' => WorkOrder::query()
                ->select('customer_name')
                ->whereColumn('customer_contact_id', 'contacts.id')
                ->whereNotNull('customer_name')
                ->latest('id')
                ->limit(1)]);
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
        return $schema->columns(2)->components([
            TextEntry::make('phone')->label('WhatsApp'),
            TextEntry::make('last_customer_name')->label('Nombre')->placeholder('—'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('phone')
            ->columns([
                TextColumn::make('phone')->label('WhatsApp')->searchable(),
                TextColumn::make('last_customer_name')->label('Nombre')->placeholder('—'),
                TextColumn::make('work_orders_count')->label('Órdenes'),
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
            'index' => ListCustomers::route('/'),
            'view' => ViewCustomer::route('/{record}'),
        ];
    }
}
