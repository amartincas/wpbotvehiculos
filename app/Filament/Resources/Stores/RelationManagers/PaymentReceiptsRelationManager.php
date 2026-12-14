<?php

namespace App\Filament\Resources\Stores\RelationManagers;

use App\Filament\Resources\Stores\StoreAdminActions;
use App\Models\PaymentReceipt;
use App\Models\Store;
use App\Models\User;
use App\Services\Billing\PaymentReceiptService;
use App\Services\Billing\SubscriptionService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Comprobantes de pago enviados por WhatsApp por el responsable (solo
 * superadmin). Son evidencia: «Registrar pago» abre el mismo formulario de
 * la pestaña Pagos con el comprobante vinculado; el pago nace recibido y se
 * valida aparte. «Rechazar» exige motivo. Nada se borra.
 */
class PaymentReceiptsRelationManager extends RelationManager
{
    protected static string $relationship = 'paymentReceipts';

    protected static ?string $title = 'Comprobantes';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return StoreAdminActions::isSuperAdmin();
    }

    public function table(Table $table): Table
    {
        $tz = SubscriptionService::billingTimezone();

        return $table
            ->description('Archivos enviados por el responsable por WhatsApp. Un comprobante no valida el pago ni activa el taller: ábralo, registre el pago con sus datos y valídelo en «Pagos».')
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('id')->label('#'),
                TextColumn::make('created_at')->label('Recibido (Bogotá)')->dateTime('d/m/Y H:i', $tz),
                TextColumn::make('sender_phone')->label('Enviado por')
                    ->description(fn (PaymentReceipt $record): ?string => $record->contact?->name),
                TextColumn::make('mime_type')->label('Archivo')
                    ->formatStateUsing(fn (PaymentReceipt $record): string => ($record->media_type === 'image' ? 'Imagen' : 'PDF') . ' · ' . number_format($record->size_bytes / 1024, 0, ',', '.') . ' KB')
                    ->url(fn (PaymentReceipt $record): string => route('payment-receipts.file', $record), shouldOpenInNewTab: true),
                TextColumn::make('status')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state): string => PaymentReceipt::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        PaymentReceipt::STATUS_LINKED => 'success',
                        PaymentReceipt::STATUS_REJECTED => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('subscription_payment_id')->label('Pago')
                    ->formatStateUsing(fn ($state): string => "#{$state}")->placeholder('—'),
                TextColumn::make('rejection_reason')->label('Motivo de rechazo')->limit(40)->placeholder('—')->toggleable(),
            ])
            ->recordActions([
                Action::make('registerPaymentFromReceipt')
                    ->label('Registrar pago')
                    ->icon('heroicon-m-banknotes')
                    ->visible(fn (PaymentReceipt $record): bool => StoreAdminActions::isSuperAdmin() && $record->isPending() && ! $this->store()->isRejected())
                    ->modalHeading(fn (PaymentReceipt $record): string => "Registrar pago desde el comprobante #{$record->id}")
                    ->modalDescription(PaymentsRelationManager::RECORD_DESCRIPTION)
                    ->schema(fn (PaymentReceipt $record): array => PaymentsRelationManager::paymentFormSchema($this->store(), $record->id))
                    ->action(fn (PaymentReceipt $record, array $data, Action $action) => PaymentsRelationManager::recordPayment(
                        $this->store(), [...$data, 'receipt_id' => $record->id], $action)),

                Action::make('rejectReceipt')
                    ->label('Rechazar')
                    ->icon('heroicon-m-x-mark')
                    ->color('danger')
                    ->visible(fn (PaymentReceipt $record): bool => StoreAdminActions::isSuperAdmin() && $record->isPending())
                    ->modalDescription('El comprobante queda rechazado con el motivo (no se borra). Se avisa al responsable por WhatsApp con este motivo, que debe ser claro para él; puede enviar otro mientras el registro siga en trámite.')
                    ->schema([Textarea::make('reason')->label('Motivo (se envía al responsable)')->required()->maxLength(500)])
                    ->action(fn (PaymentReceipt $record, array $data, Action $action) => StoreAdminActions::run($action, 'Comprobante rechazado',
                        fn (User $user) => app(PaymentReceiptService::class)->reject($record, $user, $data['reason']))),
            ]);
    }

    private function store(): Store
    {
        /** @var Store */
        return $this->getOwnerRecord();
    }
}
