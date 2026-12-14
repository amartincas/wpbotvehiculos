<?php

namespace App\Filament\Resources\Stores;

use App\Models\Store;
use App\Models\User;
use App\Services\Admin\AdminActionException;
use App\Services\Admin\StoreAdminService;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

/**
 * Acciones administrativas del taller (solo superadmin). Toda la lógica y
 * la auditoría están en StoreAdminService; aquí solo se recoge el motivo.
 */
class StoreAdminActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        return [
            self::approve(),
            self::reject(),
            self::grantDemo(),
            self::enable(),
            self::deactivate(),
        ];
    }

    public static function approve(): Action
    {
        return Action::make('approveRegistration')
            ->label('Aprobar registro')
            ->icon('heroicon-m-check-badge')
            ->color('success')
            ->visible(fn (Store $record): bool => self::isSuperAdmin() && $record->review_decision === null)
            ->modalHeading('Aprobar el registro del taller')
            ->modalDescription(fn (Store $record): string => $record->isPending()
                ? 'Aprobar acepta el registro. El taller sigue pendiente y NO opera hasta activar una suscripción pagada o conceder demo explícitamente.'
                : 'Taller histórico: la aprobación regulariza su registro y no cambia su estado actual.')
            ->schema([
                Textarea::make('reason')
                    ->label('Motivo')
                    ->helperText('Obligatorio para talleres históricos (regularización).')
                    ->required(fn (Store $record): bool => ! $record->isPending())
                    ->maxLength(1000),
            ])
            ->action(fn (Store $record, array $data, Action $action) => self::run($action, 'Registro aprobado',
                fn (User $user) => app(StoreAdminService::class)->approve($record, $user, $data['reason'] ?? null)));
    }

    public static function reject(): Action
    {
        return Action::make('rejectRegistration')
            ->label('Rechazar')
            ->icon('heroicon-m-x-circle')
            ->color('danger')
            ->visible(fn (Store $record): bool => self::isSuperAdmin() && $record->isPending() && $record->review_decision === null)
            ->modalHeading('Rechazar la solicitud')
            ->modalDescription('El taller queda inactivo y rechazado (definitivo). El solicitante puede enviar una nueva solicitud.')
            ->schema([self::reasonField()])
            ->action(fn (Store $record, array $data, Action $action) => self::run($action, 'Solicitud rechazada',
                fn (User $user) => app(StoreAdminService::class)->reject($record, $user, $data['reason'])));
    }

    public static function grantDemo(): Action
    {
        return Action::make('grantDemo')
            ->label('Conceder demo')
            ->icon('heroicon-m-beaker')
            ->color('warning')
            ->visible(fn (Store $record): bool => self::isSuperAdmin() && $record->isApproved()
                && in_array($record->status, [Store::STATUS_PENDING, Store::STATUS_INACTIVE], true))
            ->modalHeading('Conceder demo')
            ->modalDescription(fn (): string => \App\Models\StoreSubscription::enforcesPaymentRule()
                ? 'En demo el taller OPERA SIN PAGO. Es una decisión explícita, separada de la suscripción pagada, y queda auditada.'
                : 'Atención: con la regla actual (SUBSCRIPTIONS_ENFORCE_PAYMENT_RULE desactivada) un taller en demo SOLO opera si además tiene una suscripción vigente. Es una decisión explícita y queda auditada.')
            ->schema([self::reasonField()])
            ->action(fn (Store $record, array $data, Action $action) => self::run($action, 'Demo concedido',
                fn (User $user) => app(StoreAdminService::class)->grantDemo($record, $user, $data['reason'])));
    }

    public static function enable(): Action
    {
        return Action::make('enableStore')
            ->label('Habilitar')
            ->icon('heroicon-m-play')
            ->color('success')
            ->visible(fn (Store $record): bool => self::isSuperAdmin() && $record->isApproved()
                && $record->status !== Store::STATUS_ACTIVE && $record->hasValidatedSubscription())
            ->modalHeading('Habilitar el taller (active)')
            ->modalDescription('Requiere una suscripción vigente respaldada por un pago validado.')
            ->schema([
                Textarea::make('reason')->label('Motivo (opcional)')->maxLength(1000),
            ])
            ->action(fn (Store $record, array $data, Action $action) => self::run($action, 'Taller habilitado',
                fn (User $user) => app(StoreAdminService::class)->enable($record, $user, $data['reason'] ?? null)));
    }

    public static function deactivate(): Action
    {
        return Action::make('deactivateStore')
            ->label('Desactivar')
            ->icon('heroicon-m-pause')
            ->color('gray')
            ->visible(fn (Store $record): bool => self::isSuperAdmin()
                && (in_array($record->status, [Store::STATUS_ACTIVE, Store::STATUS_DEMO], true)
                    || ($record->isPending() && $record->isApproved())))
            ->modalHeading('Desactivar el taller')
            ->modalDescription('El taller deja de operar. Sus suscripciones y encargados no cambian.')
            ->schema([self::reasonField()])
            ->action(fn (Store $record, array $data, Action $action) => self::run($action, 'Taller desactivado',
                fn (User $user) => app(StoreAdminService::class)->deactivate($record, $user, $data['reason'])));
    }

    private static function reasonField(): Textarea
    {
        return Textarea::make('reason')->label('Motivo')->required()->maxLength(1000);
    }

    /**
     * Ejecuta la operación; si una regla de negocio la impide, informa y
     * mantiene el modal abierto.
     */
    public static function run(Action $action, string $success, Closure $operation): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User && $user->is_super_admin, 403);

        try {
            $operation($user);
        } catch (AdminActionException $e) {
            Notification::make()->title('No se pudo completar')->body($e->getMessage())->danger()->send();
            $action->halt();
        }

        Notification::make()->title($success)->success()->send();
    }

    public static function isSuperAdmin(): bool
    {
        return (bool) Auth::user()?->is_super_admin;
    }
}
