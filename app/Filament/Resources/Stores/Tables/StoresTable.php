<?php

namespace App\Filament\Resources\Stores\Tables;

use App\Models\Store;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class StoresTable
{
    private const STATUS_LABELS = [
        Store::STATUS_PENDING => 'Pendiente',
        Store::STATUS_ACTIVE => 'Activo',
        Store::STATUS_DEMO => 'Demo',
        Store::STATUS_INACTIVE => 'Inactivo',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('registeredBy'))
            ->columns([
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('city')
                    ->label('Ciudad')
                    ->searchable()
                    ->placeholder('—'),
                // Solo los registros hechos por WhatsApp tienen solicitante.
                TextColumn::make('registeredBy.phone')
                    ->label('Registrado por')
                    ->description(fn (Store $record): ?string => $record->registeredBy?->name)
                    ->searchable()
                    ->placeholder('Panel')
                    ->visible(fn (): bool => (bool) auth()->user()?->is_super_admin),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        Store::STATUS_ACTIVE => 'success',
                        Store::STATUS_DEMO => 'info',
                        Store::STATUS_PENDING => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('review_decision')
                    ->label('Revisión')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        Store::REVIEW_APPROVED => 'Aprobado',
                        Store::REVIEW_REJECTED => 'Rechazado',
                        default => 'Sin revisar',
                    })
                    ->placeholder('Sin revisar'),
                TextColumn::make('personality_type')
                    ->badge(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label('Estado')->options(self::STATUS_LABELS),
                Filter::make('awaiting_review')->label('Pendientes de revisión')
                    ->query(fn (Builder $query) => $query->where('status', Store::STATUS_PENDING)->whereNull('review_decision')),
                Filter::make('approved_not_enabled')->label('Aprobados sin habilitar')
                    ->query(fn (Builder $query) => $query->where('status', Store::STATUS_PENDING)->where('review_decision', Store::REVIEW_APPROVED)),
            ])
            // Sin borrado masivo: un taller con pagos o auditoría no se borra.
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
