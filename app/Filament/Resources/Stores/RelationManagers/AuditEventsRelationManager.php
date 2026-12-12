<?php

namespace App\Filament\Resources\Stores\RelationManagers;

use App\Filament\Resources\Stores\StoreAdminActions;
use App\Services\Billing\SubscriptionService;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Historial administrativo del taller. Solo lectura: no se crea, edita ni borra. */
class AuditEventsRelationManager extends RelationManager
{
    protected static string $relationship = 'auditEvents';

    protected static ?string $title = 'Auditoría';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return StoreAdminActions::isSuperAdmin();
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Fecha (Bogotá)')->dateTime('d/m/Y H:i:s', SubscriptionService::billingTimezone()),
                TextColumn::make('action')->label('Acción')->badge(),
                TextColumn::make('subject_type')->label('Entidad')
                    ->formatStateUsing(fn ($state, $record): string => "{$state} #{$record->subject_id}"),
                TextColumn::make('user.name')->label('Usuario')->placeholder('Sistema'),
                TextColumn::make('source')->label('Origen'),
                TextColumn::make('reason')->label('Motivo')->limit(50)->placeholder('—')->wrap(),
                TextColumn::make('before_json')->label('Antes')
                    ->state(fn ($record): string => json_encode($record->before, JSON_UNESCAPED_UNICODE))
                    ->limit(60)->toggleable(),
                TextColumn::make('after_json')->label('Después')
                    ->state(fn ($record): string => json_encode($record->after, JSON_UNESCAPED_UNICODE))
                    ->limit(60)->toggleable(),
            ]);
    }
}
