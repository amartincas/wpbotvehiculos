<?php

namespace App\Filament\Resources\Stores\RelationManagers;

use App\Filament\Resources\Stores\StoreAdminActions;
use App\Models\PaymentReceipt;
use App\Models\Store;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Billing\SubscriptionService;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Pagos de suscripción del taller (registro manual, sin pasarela). Ningún
 * pago se edita ni se borra: solo se valida, se rechaza o se revierte.
 */
class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $title = 'Pagos';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return StoreAdminActions::isSuperAdmin();
    }

    public const RECORD_DESCRIPTION = 'El pago queda RECIBIDO, sin validar: no habilita el taller. No registre datos de tarjetas. El periodo se calcula al activar la suscripción, no al registrar el pago.';

    /**
     * Formulario de «Registrar pago» (también desde un comprobante de
     * WhatsApp, que llega preseleccionado). Lo valida SubscriptionService.
     */
    public static function paymentFormSchema(Store $store, ?int $receiptId = null): array
    {
        return [
            Select::make('receipt_id')->label('Desde el comprobante de WhatsApp (opcional)')
                ->options(fn () => $store->paymentReceipts()->where('status', PaymentReceipt::STATUS_PENDING)->latest('id')->get()
                    ->mapWithKeys(fn (PaymentReceipt $r) => [$r->id => $r->label()])->all())
                ->default($receiptId)
                ->disabled($receiptId !== null)
                ->dehydrated()
                ->helperText('Copie monto, método, referencia y fecha del comprobante. El comprobante queda vinculado al pago.')
                ->native(false),
            Select::make('plan_code')->label('Plan')
                ->options(collect(SubscriptionService::enabledPlans())->map(fn (array $plan) => $plan['label'])->all())
                ->required()->native(false),
            TextInput::make('amount')->label('Monto pagado')->numeric()->minValue(0.01)->required(),
            TextInput::make('currency')->label('Moneda')->default(config('subscriptions.default_currency', 'COP'))->length(3)->required(),
            Select::make('method')->label('Método')->options(SubscriptionService::paymentMethods())->required()->native(false),
            TextInput::make('reference')->label('Referencia de la transacción')
                ->helperText('Obligatoria para transferencia y consignación.')->maxLength(100),
            DatePicker::make('received_at')->label('Fecha de recepción')
                ->default(fn () => CarbonImmutable::now(SubscriptionService::billingTimezone())->toDateString())
                ->required(),
            Select::make('replaces_payment_id')->label('Corrige al pago rechazado (opcional)')
                ->options(fn () => $store->payments()
                    ->where('status', SubscriptionPayment::STATUS_REJECTED)
                    ->pluck('id', 'id')->map(fn ($id) => "Pago #{$id}")->all())
                ->native(false),
            Textarea::make('notes')->label('Notas')->rows(2)->maxLength(1000),
            Checkbox::make('confirm_duplicate')
                ->label('Confirmo que no es un pago duplicado (solo si el sistema lo advierte)'),
        ];
    }

    public static function recordPayment(Store $store, array $data, Action $action): void
    {
        StoreAdminActions::run($action, 'Pago registrado (pendiente de validar)',
            fn (User $user) => app(SubscriptionService::class)->recordPayment($store, $data, $user, (bool) ($data['confirm_duplicate'] ?? false)));
    }

    public function table(Table $table): Table
    {
        $tz = SubscriptionService::billingTimezone();

        return $table
            ->description('Recibido → Validar (con evidencia) → la suscripción se activa en la pestaña «Suscripciones». Un pago recibido sin validar NO habilita el taller.')
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('id')->label('#'),
                TextColumn::make('received_at')->label('Recibido')->date('d/m/Y'),
                TextColumn::make('plan_code')->label('Plan')
                    ->formatStateUsing(fn (SubscriptionPayment $record): string => "{$record->duration_value} " . ($record->duration_unit === 'day' ? 'días' : 'meses')),
                TextColumn::make('amount')->label('Monto')
                    ->formatStateUsing(fn (SubscriptionPayment $record): string => number_format((float) $record->amount, 2, ',', '.') . ' ' . $record->currency),
                TextColumn::make('method')->label('Método')
                    ->formatStateUsing(fn (string $state): string => SubscriptionService::paymentMethods()[$state] ?? $state),
                TextColumn::make('reference')->label('Referencia')->placeholder('—'),
                TextColumn::make('status')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        SubscriptionPayment::STATUS_VALIDATED => 'Validado',
                        SubscriptionPayment::STATUS_REJECTED => 'Rechazado',
                        default => 'Recibido',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        SubscriptionPayment::STATUS_VALIDATED => 'success',
                        SubscriptionPayment::STATUS_REJECTED => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('validated_at')->label('Validado')->dateTime('d/m/Y H:i', $tz)->placeholder('—')->toggleable(),
                TextColumn::make('rejection_reason')->label('Motivo de rechazo')->limit(40)->placeholder('—')->toggleable(),
                TextColumn::make('subscription.id')->label('Suscripción')
                    ->formatStateUsing(fn (SubscriptionPayment $record): string => "#{$record->subscription->id}: "
                        . $record->subscription->starts_at->copy()->setTimezone($tz)->format('d/m/Y')
                        . ' – ' . $record->subscription->ends_at->copy()->setTimezone($tz)->format('d/m/Y'))
                    ->placeholder(fn (SubscriptionPayment $record): string => $record->isValidated() ? 'Libre: activar suscripción' : '—'),
                TextColumn::make('receipt.id')->label('Comprobante')
                    ->formatStateUsing(fn ($state): string => "Ver #{$state}")
                    ->url(fn (SubscriptionPayment $record): ?string => $record->receipt ? route('payment-receipts.file', $record->receipt) : null, shouldOpenInNewTab: true)
                    ->placeholder('—'),
            ])
            ->headerActions([
                Action::make('recordPayment')
                    ->label('Registrar pago')
                    ->icon('heroicon-m-banknotes')
                    ->visible(fn (): bool => StoreAdminActions::isSuperAdmin() && ! $this->getOwnerRecord()->isRejected())
                    ->modalDescription(self::RECORD_DESCRIPTION)
                    ->schema(fn (): array => self::paymentFormSchema($this->getOwnerRecord()))
                    ->action(fn (array $data, Action $action) => self::recordPayment($this->getOwnerRecord(), $data, $action)),
            ])
            ->recordActions([
                Action::make('validatePayment')
                    ->label('Validar')
                    ->icon('heroicon-m-check')
                    ->color('success')
                    ->visible(fn (SubscriptionPayment $record): bool => StoreAdminActions::isSuperAdmin()
                        && $record->isReceived() && ! $this->getOwnerRecord()->isRejected())
                    ->modalDescription('Validar no activa la suscripción. Una vez validado, el pago no se puede modificar.')
                    ->schema([
                        Textarea::make('note')->label('Nota de validación (evidencia)')->required()->maxLength(1000),
                    ])
                    ->action(fn (SubscriptionPayment $record, array $data, Action $action) => StoreAdminActions::run($action, 'Pago validado',
                        fn (User $user) => app(SubscriptionService::class)->validatePayment($record, $user, $data['note']))),

                Action::make('rejectPayment')
                    ->label('Rechazar')
                    ->icon('heroicon-m-x-mark')
                    ->color('danger')
                    ->visible(fn (SubscriptionPayment $record): bool => StoreAdminActions::isSuperAdmin() && $record->isReceived())
                    ->schema([
                        Textarea::make('reason')->label('Motivo')->required()->maxLength(1000),
                    ])
                    ->action(fn (SubscriptionPayment $record, array $data, Action $action) => StoreAdminActions::run($action, 'Pago rechazado',
                        fn (User $user) => app(SubscriptionService::class)->rejectPayment($record, $user, $data['reason']))),

                Action::make('revertValidation')
                    ->label('Revertir validación')
                    ->icon('heroicon-m-arrow-uturn-left')
                    ->color('danger')
                    ->visible(fn (SubscriptionPayment $record): bool => StoreAdminActions::isSuperAdmin() && $record->isValidated())
                    ->modalHeading('Revertir la validación del pago')
                    ->modalDescription('El pago pasa a rechazado conservando todos sus datos y la suscripción que respalda se desactiva. No se puede deshacer.')
                    ->schema([
                        Textarea::make('reason')->label('Motivo')->required()->maxLength(1000),
                    ])
                    ->action(fn (SubscriptionPayment $record, array $data, Action $action) => StoreAdminActions::run($action, 'Validación revertida',
                        fn (User $user) => app(SubscriptionService::class)->revertValidation($record, $user, $data['reason']))),
            ]);
    }
}
