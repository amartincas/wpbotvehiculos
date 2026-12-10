<?php

namespace App\Filament\Resources\Stores\RelationManagers;

use App\Models\StoreSubscription;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * Suscripciones del taller (activación/renovación MANUAL, sin pasarela de
 * pago). Solo el superadmin crea o edita; el taller las ve en solo lectura.
 * No se borran: un periodo se cancela (historial auditable).
 */
class SubscriptionsRelationManager extends RelationManager
{
    protected static string $relationship = 'subscriptions';

    protected static ?string $title = 'Suscripción';

    private static function isSuperAdmin(): bool
    {
        return (bool) Auth::user()?->is_super_admin;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            DateTimePicker::make('starts_at')
                ->label('Inicio')
                ->default(now())
                ->required(),

            DateTimePicker::make('ends_at')
                ->label('Fin')
                ->default(now()->addMonth())
                ->required()
                ->after('starts_at'),

            Select::make('status')
                ->label('Estado')
                ->options([
                    StoreSubscription::STATUS_ACTIVE => 'Activa',
                    StoreSubscription::STATUS_CANCELLED => 'Cancelada',
                ])
                ->default(StoreSubscription::STATUS_ACTIVE)
                ->required()
                ->native(false),

            Textarea::make('notes')
                ->label('Notas (pago, acuerdo, prueba…)')
                ->rows(2)
                ->maxLength(1000)
                ->columnSpanFull(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('ends_at', 'desc')
            ->columns([
                TextColumn::make('starts_at')->label('Inicio')->dateTime('d/m/Y H:i'),
                TextColumn::make('ends_at')->label('Fin')->dateTime('d/m/Y H:i'),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === StoreSubscription::STATUS_ACTIVE ? 'Activa' : 'Cancelada')
                    ->color(fn (string $state): string => $state === StoreSubscription::STATUS_ACTIVE ? 'success' : 'gray'),
                IconColumn::make('vigente')
                    ->label('Vigente')
                    ->state(fn (StoreSubscription $record): bool => $record->isCurrent())
                    ->boolean(),
                TextColumn::make('notes')->label('Notas')->limit(40)->toggleable(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Registrar periodo')
                    ->visible(fn (): bool => self::isSuperAdmin())
                    ->mutateDataUsing(fn (array $data): array => [...$data, 'created_by_user_id' => Auth::id()]),
            ])
            ->recordActions([
                EditAction::make()->visible(fn (): bool => self::isSuperAdmin()),
            ]);
    }
}
