<?php

namespace App\Filament\Resources\Stores\RelationManagers;

use App\Filament\Resources\Stores\StoreAdminActions;
use App\Models\RegistrantNotification;
use App\Services\Billing\SubscriptionService;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Avisos al responsable por WhatsApp (activación, comprobante rechazado). Solo lectura. */
class RegistrantNotificationsRelationManager extends RelationManager
{
    protected static string $relationship = 'registrantNotifications';

    protected static ?string $title = 'Avisos al responsable';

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
        $tz = SubscriptionService::billingTimezone();

        return $table
            ->defaultSort('id', 'desc')
            ->description('Los fallos temporales de Meta se reintentan solos (hasta ' . \App\Services\Registration\RegistrantNotificationService::MAX_ATTEMPTS
                . ' intentos). «Sin confirmar» no se reintenta porque el mensaje pudo haber llegado.')
            ->columns([
                TextColumn::make('created_at')->label('Creado (Bogotá)')->dateTime('d/m/Y H:i', $tz),
                TextColumn::make('kind')->label('Aviso')->formatStateUsing(fn (string $state): string => RegistrantNotification::KIND_LABELS[$state] ?? $state),
                TextColumn::make('status')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state): string => RegistrantNotification::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        RegistrantNotification::STATUS_SENT => 'success',
                        RegistrantNotification::STATUS_FAILED => 'danger',
                        RegistrantNotification::STATUS_UNCERTAIN => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('attempts')->label('Intentos'),
                TextColumn::make('outcome')->label('Canal / resultado')->placeholder('—'),
                TextColumn::make('last_error')->label('Último error')->placeholder('—')->limit(80)->wrap(),
                TextColumn::make('next_attempt_at')->label('Próximo intento')->dateTime('d/m/Y H:i', $tz)->placeholder('—'),
                TextColumn::make('sent_at')->label('Enviado')->dateTime('d/m/Y H:i', $tz)->placeholder('—'),
            ]);
    }
}
