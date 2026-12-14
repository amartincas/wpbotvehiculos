<?php

namespace App\Filament\Resources\Stores\Schemas;

use App\Models\PaymentReceipt;
use App\Models\Store;
use App\Models\StoreSubscription;
use App\Models\SubscriptionPayment;
use App\Services\Billing\SubscriptionService;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;

/**
 * Resumen de solo lectura (superadmin) del ciclo comercial del taller y el
 * SIGUIENTE paso para activarlo, con los nombres exactos de los botones.
 * No ejecuta nada: las acciones siguen en el encabezado y en las pestañas
 * Pagos / Comprobantes / Suscripciones (StoreAdminService y
 * SubscriptionService aplican todas las reglas).
 */
class StoreActivationStatus
{
    public static function section(): Section
    {
        return Section::make('Estado comercial y activación')
            ->description('Ruta pagada: aprobar registro → registrar pago (desde el comprobante si llegó por WhatsApp) → validar pago → activar suscripción con «Habilitar el taller». Demo es una alternativa explícita, sin pago.')
            ->visible(fn (?Store $record): bool => $record !== null && (bool) auth()->user()?->is_super_admin)
            ->columns(3)
            ->columnSpanFull()
            ->schema([
                TextEntry::make('activation_review')
                    ->label('Registro')
                    ->state(fn (Store $record): string => match (true) {
                        $record->isRejected() => 'Rechazado',
                        $record->isApproved() => 'Aprobado',
                        default => 'Pendiente de revisión',
                    }),
                TextEntry::make('activation_status')
                    ->label('Estado del taller')
                    ->state(fn (Store $record): string => [
                        Store::STATUS_PENDING => 'Pendiente', Store::STATUS_ACTIVE => 'Activo',
                        Store::STATUS_DEMO => 'Demo', Store::STATUS_INACTIVE => 'Inactivo',
                    ][$record->status] ?? $record->status),
                TextEntry::make('activation_operable')
                    ->label('Puede operar por WhatsApp')
                    ->state(fn (Store $record): string => $record->canOperateWorkshop() ? 'Sí' : 'No'),
                TextEntry::make('activation_subscription')
                    ->label('Suscripción vigente')
                    ->state(fn (Store $record): string => self::subscriptionText($record)),
                TextEntry::make('activation_payments')
                    ->label('Pagos')
                    ->state(fn (Store $record): string => self::paymentsText($record)),
                TextEntry::make('activation_receipts')
                    ->label('Comprobantes por WhatsApp')
                    ->state(fn (Store $record): string => self::receiptsText($record)),
                TextEntry::make('activation_next_step')
                    ->label('Siguiente paso')
                    ->state(fn (Store $record): string => self::nextStep($record))
                    ->columnSpanFull(),
            ]);
    }

    /** Siguiente acción para que el taller opere, según el estado real (mismas reglas que los servicios). */
    public static function nextStep(Store $store): string
    {
        if ($store->isRejected()) {
            return 'Solicitud rechazada: no admite pagos ni activación. El historial se conserva.';
        }

        if ($store->canOperateWorkshop()) {
            return $store->isDemo()
                ? 'Operando en demo (sin pago). Para pasar a suscripción pagada: registre y valide un pago y active la suscripción.'
                : 'Operando con suscripción pagada. Nada pendiente.';
        }

        $receipts = $store->paymentReceipts()->where('status', PaymentReceipt::STATUS_PENDING)->count();
        $receiptHint = $receipts > 0 ? " Hay {$receipts} comprobante(s) por revisar en la pestaña «Comprobantes»." : '';

        if (! $store->isApproved()) {
            return 'Revise la solicitud y pulse «Aprobar registro» (o «Rechazar»). La aprobación no activa el taller.' . $receiptHint;
        }

        if ($store->hasValidatedSubscription()) {
            return 'Tiene una suscripción vigente con pago validado: pulse «Habilitar» en el encabezado.';
        }

        if (app(SubscriptionService::class)->availablePayments($store)->isNotEmpty()) {
            return 'Hay un pago validado sin usar: en la pestaña «Suscripciones» pulse «Activar suscripción» y marque «Habilitar el taller».';
        }

        if ($store->payments()->where('status', SubscriptionPayment::STATUS_RECEIVED)->exists()) {
            return 'Hay un pago recibido sin validar: en la pestaña «Pagos» revíselo y pulse «Validar» (o «Rechazar»). Un pago recibido no habilita el taller.';
        }

        $demo = StoreSubscription::enforcesPaymentRule()
            ? ' Alternativa sin pago: «Conceder demo».'
            : ' «Conceder demo» no basta con la regla actual: en demo también se exige una suscripción vigente.';

        return ($receipts > 0
            ? 'Revise el comprobante en la pestaña «Comprobantes» y pulse «Registrar pago» en él (o «Rechazar»).'
            : 'Registre el pago en la pestaña «Pagos» con «Registrar pago».') . $demo;
    }

    private static function subscriptionText(Store $store): string
    {
        $current = $store->subscriptions()->current()->orderByDesc('ends_at')->first();

        if ($current === null) {
            return 'Ninguna';
        }

        return 'Hasta ' . $current->ends_at->copy()->setTimezone(SubscriptionService::billingTimezone())->format('d/m/Y H:i')
            . ' (Bogotá)' . ($current->subscription_payment_id ? " · pago #{$current->subscription_payment_id}" : ' · sin pago (histórica)');
    }

    private static function paymentsText(Store $store): string
    {
        $counts = $store->payments()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return sprintf('%d recibido(s) sin validar · %d validado(s) · %d rechazado(s)',
            $counts[SubscriptionPayment::STATUS_RECEIVED] ?? 0,
            $counts[SubscriptionPayment::STATUS_VALIDATED] ?? 0,
            $counts[SubscriptionPayment::STATUS_REJECTED] ?? 0);
    }

    private static function receiptsText(Store $store): string
    {
        $counts = $store->paymentReceipts()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return sprintf('%d por revisar · %d con pago registrado · %d rechazado(s)',
            $counts[PaymentReceipt::STATUS_PENDING] ?? 0,
            $counts[PaymentReceipt::STATUS_LINKED] ?? 0,
            $counts[PaymentReceipt::STATUS_REJECTED] ?? 0);
    }
}
