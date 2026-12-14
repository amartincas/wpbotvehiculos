<?php

namespace App\Filament\Resources\Stores\RelationManagers;

use App\Filament\Resources\Stores\StoreAdminActions;
use App\Models\Store;
use App\Models\StoreSubscription;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Billing\SubscriptionService;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Suscripciones del taller. El periodo nunca se escribe a mano: se activa
 * con un pago validado y libre (inicio contiguo calculado). No hay edición
 * libre ni borrado; los cambios de vencimiento son excepciones auditadas.
 */
class SubscriptionsRelationManager extends RelationManager
{
    protected static string $relationship = 'subscriptions';

    protected static ?string $title = 'Suscripciones';

    public function table(Table $table): Table
    {
        $tz = SubscriptionService::billingTimezone();

        return $table
            ->description('Una suscripción se crea SOLO desde un pago validado y libre (pestaña «Pagos»): «Activar suscripción» calcula el periodo. Marque «Habilitar el taller» para que pase a activo en la misma operación. Requiere el registro aprobado.')
            ->emptyStateHeading('Sin suscripciones')
            ->emptyStateDescription(fn (): string => $this->store()->isApproved()
                ? 'Registre y valide un pago en la pestaña «Pagos»; luego pulse «Activar suscripción».'
                : 'Primero apruebe el registro del taller («Aprobar registro»).')
            ->defaultSort('ends_at', 'desc')
            ->columns([
                TextColumn::make('id')->label('#'),
                TextColumn::make('starts_at')->label('Inicio (Bogotá)')->dateTime('d/m/Y H:i', $tz),
                TextColumn::make('ends_at')->label('Fin exclusivo (Bogotá)')->dateTime('d/m/Y H:i', $tz),
                TextColumn::make('status')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === StoreSubscription::STATUS_ACTIVE ? 'Activa' : 'Cancelada')
                    ->color(fn (string $state): string => $state === StoreSubscription::STATUS_ACTIVE ? 'success' : 'gray'),
                IconColumn::make('vigente')
                    ->label('Vigente')
                    ->state(fn (StoreSubscription $record): bool => $record->isCurrent())
                    ->boolean(),
                TextColumn::make('subscription_payment_id')->label('Pago')
                    ->formatStateUsing(fn ($state): string => "#{$state}")
                    ->placeholder('Sin pago (histórica)'),
                IconColumn::make('period_override')->label('Excepción')->boolean()->toggleable(),
                TextColumn::make('deactivation_reason')->label('Motivo de cancelación')->limit(40)->placeholder('—')->toggleable(),
                TextColumn::make('notes')->label('Notas')->limit(40)->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                Action::make('activateSubscription')
                    ->label('Activar suscripción')
                    ->icon('heroicon-m-bolt')
                    ->visible(fn (): bool => StoreAdminActions::isSuperAdmin() && $this->store()->isApproved())
                    ->modalDescription(fn (): string => 'Inicio calculado: '
                        . app(SubscriptionService::class)->nextStart($this->store())->setTimezone(SubscriptionService::billingTimezone())->format('d/m/Y H:i')
                        . ' (hora Bogotá). El fin se calcula con la duración copiada en el pago.')
                    ->schema([
                        Select::make('payment_id')->label('Pago validado')
                            ->options(fn () => app(SubscriptionService::class)->availablePayments($this->store())
                                ->mapWithKeys(fn (SubscriptionPayment $p) => [$p->id => "Pago #{$p->id} · {$p->duration_value} "
                                    . ($p->duration_unit === 'day' ? 'días' : 'meses') . ' · ' . number_format((float) $p->amount, 2, ',', '.') . " {$p->currency}"])
                                ->all())
                            ->required()
                            ->native(false),
                        Checkbox::make('enable_store')
                            ->label('Habilitar el taller (active) en la misma operación')
                            ->default(fn (): bool => $this->store()->status !== Store::STATUS_ACTIVE)
                            ->visible(fn (): bool => $this->store()->status !== Store::STATUS_ACTIVE),
                    ])
                    ->action(function (array $data, Action $action) {
                        StoreAdminActions::run($action, 'Suscripción activada', function (User $user) use ($data) {
                            $payment = SubscriptionPayment::where('store_id', $this->store()->id)->findOrFail($data['payment_id']);

                            app(SubscriptionService::class)->activate($this->store(), $payment, $user, (bool) ($data['enable_store'] ?? false));
                        });
                    }),
            ])
            ->recordActions([
                Action::make('deactivateSubscription')
                    ->label('Desactivar')
                    ->icon('heroicon-m-no-symbol')
                    ->color('danger')
                    ->visible(fn (StoreSubscription $record): bool => StoreAdminActions::isSuperAdmin() && ! $record->isCancelled())
                    ->modalDescription('Definitivo: no se reactiva. El estado del taller no cambia y el pago sigue consumido.')
                    ->schema([Textarea::make('reason')->label('Motivo')->required()->maxLength(1000)])
                    ->action(fn (StoreSubscription $record, array $data, Action $action) => StoreAdminActions::run($action, 'Suscripción desactivada',
                        fn (User $user) => app(SubscriptionService::class)->deactivate($record, $user, $data['reason']))),

                Action::make('changeExpiry')
                    ->label('Ajustar vencimiento')
                    ->icon('heroicon-m-calendar')
                    ->color('warning')
                    ->visible(fn (StoreSubscription $record): bool => StoreAdminActions::isSuperAdmin() && ! $record->isCancelled())
                    ->modalHeading('Excepción: ajustar vencimiento')
                    ->modalDescription('El inicio no cambia. El nuevo fin es exclusivo (00:00 hora Bogotá del día elegido) y no puede solapar otra suscripción.')
                    ->schema([
                        DatePicker::make('ends_on')->label('Nuevo fin (exclusivo)')->required(),
                        Textarea::make('reason')->label('Motivo de la excepción')->required()->maxLength(1000),
                    ])
                    ->action(fn (StoreSubscription $record, array $data, Action $action) => StoreAdminActions::run($action, 'Vencimiento ajustado',
                        fn (User $user) => app(SubscriptionService::class)->changeExpiry(
                            $record, SubscriptionService::billingDateToUtc($data['ends_on']), $user, $data['reason']))),

                Action::make('linkLegacy')
                    ->label('Vincular pago')
                    ->icon('heroicon-m-link')
                    ->visible(fn (StoreSubscription $record): bool => StoreAdminActions::isSuperAdmin()
                        && $record->subscription_payment_id === null && ! $record->isCancelled())
                    ->modalHeading('Regularizar: vincular un pago real validado')
                    ->modalDescription('Si la duración pagada no coincide con el periodo existente, el motivo es obligatorio y queda como excepción.')
                    ->schema([
                        Select::make('payment_id')->label('Pago validado')
                            ->options(fn () => app(SubscriptionService::class)->availablePayments($this->store())
                                ->mapWithKeys(fn (SubscriptionPayment $p) => [$p->id => "Pago #{$p->id} · {$p->duration_value} "
                                    . ($p->duration_unit === 'day' ? 'días' : 'meses')])
                                ->all())
                            ->required()
                            ->native(false),
                        Textarea::make('reason')->label('Motivo')->maxLength(1000),
                    ])
                    ->action(function (StoreSubscription $record, array $data, Action $action) {
                        StoreAdminActions::run($action, 'Pago vinculado', function (User $user) use ($record, $data) {
                            $payment = SubscriptionPayment::where('store_id', $this->store()->id)->findOrFail($data['payment_id']);

                            app(SubscriptionService::class)->linkLegacy($record, $payment, $user, $data['reason'] ?? null);
                        });
                    }),
            ]);
    }

    private function store(): Store
    {
        /** @var Store */
        return $this->getOwnerRecord();
    }
}
