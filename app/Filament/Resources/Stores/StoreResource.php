<?php

namespace App\Filament\Resources\Stores;

use App\Filament\Resources\Stores\Pages\CreateStore;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Stores\Pages\ListStores;
use App\Filament\Resources\Stores\Pages\ViewStore;
use App\Filament\Resources\Stores\RelationManagers\AuditEventsRelationManager;
use App\Filament\Resources\Stores\RelationManagers\PaymentReceiptsRelationManager;
use App\Filament\Resources\Stores\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\Stores\RelationManagers\RegistrantNotificationsRelationManager;
use App\Filament\Resources\Stores\RelationManagers\SubscriptionsRelationManager;
use App\Filament\Resources\Stores\Schemas\StoreForm;
use App\Filament\Resources\Stores\Schemas\StoreInfolist;
use App\Filament\Resources\Stores\Tables\StoresTable;
use App\Models\Store;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class StoreResource extends Resource
{
    protected static ?string $model = Store::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::BuildingLibrary;

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        // Superusers see all stores, regular users only see their own
        if (!Auth::user()?->is_super_admin) {
            $query->where('id', Auth::user()?->store_id);
        }

        return $query;
    }

    /** Solicitudes pendientes de revisión. */
    public static function getNavigationBadge(): ?string
    {
        $pending = Store::where('status', Store::STATUS_PENDING)->whereNull('review_decision')->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /** Solo el superadmin da de alta talleres (nacen pendientes, vía StoreAdminService). */
    public static function canCreate(): bool
    {
        return (bool) Auth::user()?->is_super_admin;
    }

    /** Un taller con pagos o historial de auditoría no se borra (la auditoría es permanente). */
    public static function canDelete(Model $record): bool
    {
        return (bool) Auth::user()?->is_super_admin
            && ! $record->payments()->exists()
            && ! $record->auditEvents()->exists();
    }

    public static function canDeleteAny(): bool
    {
        return (bool) Auth::user()?->is_super_admin;
    }

    public static function table(Table $table): Table
    {
        return StoresTable::configure($table);
    }

    public static function form(\Filament\Schemas\Schema $schema): \Filament\Schemas\Schema
    {
        return StoreForm::configure($schema);
    }

    public static function getRelations(): array
    {
        // En el orden del flujo: comprobante → pago → suscripción.
        return [
            PaymentReceiptsRelationManager::class,
            PaymentsRelationManager::class,
            SubscriptionsRelationManager::class,
            RegistrantNotificationsRelationManager::class,
            AuditEventsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStores::route('/'),
            'create' => CreateStore::route('/create'),
            'view' => ViewStore::route('/{record}'),
            'edit' => EditStore::route('/{record}/edit'),
        ];
    }
}
