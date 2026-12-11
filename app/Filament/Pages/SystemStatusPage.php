<?php

namespace App\Filament\Pages;

use App\Models\Store;
use App\Models\WhatsAppMessage;
use App\Services\Platform\PlatformSettings;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class SystemStatusPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-signal';
    protected static ?string $navigationLabel = 'Estado del Sistema';
    protected static ?string $title = 'Estado del Sistema';
    protected static ?string $slug = 'system-status';

    protected string $view = 'filament.pages.system-status-page';

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->is_super_admin;
    }

    /**
     * Computed fresh on every render (and on each wire:poll tick) so the
     * page always reflects current state without a manual refresh.
     */
    public function getStatusData(): array
    {
        return [
            'meta' => $this->checkMetaConnection(),
            'ai' => $this->checkAiConfigured(),
            'queue' => $this->checkQueueHealth(),
            'deliveries' => $this->checkRecentDeliveries(),
            'recentFailures' => $this->recentFailures(),
        ];
    }

    /**
     * Configuración del número CENTRAL (panel o .env) y de la Meta App
     * (.env). La prueba en vivo contra Meta está en Configuración Plataforma.
     */
    protected function checkMetaConnection(): array
    {
        $whatsapp = PlatformSettings::whatsapp();

        $missing = array_keys(array_filter([
            'META_APP_SECRET' => blank(config('services.whatsapp.app_secret')),
            'META_VERIFY_TOKEN' => blank(config('services.whatsapp.verify_token')),
            'Phone Number ID' => $whatsapp->phoneNumberId === '',
            'Access Token' => $whatsapp->accessToken === '',
        ]));

        $operable = Store::operational()->get()->filter(fn (Store $store) => $store->canOperateWorkshop())->count();
        $summary = 'Número central ' . ($whatsapp->displayPhone ?: '(sin número visible configurado)')
            . ' (fuente: ' . self::sourceLabel($whatsapp->source) . ')'
            . ". {$operable} taller(es) operativos con suscripción vigente.";

        if ($missing) {
            return ['ok' => false, 'level' => 'error', 'label' => '❌ Problema', 'message' => 'Falta configurar: ' . implode(', ', $missing) . '. ' . $summary];
        }

        return self::withConnection(PlatformSettings::whatsappConnection(), $summary, 'Probar WhatsApp');
    }

    /**
     * "Conectado" solo si la última prueba externa fue exitosa con las
     * credenciales activas; configurado sin prueba = "Sin verificar".
     */
    private static function withConnection(array $connection, string $summary, string $testLabel): array
    {
        return match ($connection['state']) {
            PlatformSettings::CONNECTED => ['ok' => true, 'level' => 'ok', 'label' => '✅ Conectado', 'message' => $summary],
            PlatformSettings::FAILED => ['ok' => false, 'level' => 'error', 'label' => '❌ Rechazado', 'message' => ucfirst(\App\Services\Platform\CheckResult::kindLabel((string) $connection['kind'])) . '. ' . $summary],
            default => ['ok' => false, 'level' => 'warn', 'label' => '⚠️ Sin verificar', 'message' => "Usa «{$testLabel}» en Configuración Plataforma. {$summary}"],
        };
    }

    protected function checkAiConfigured(): array
    {
        $primary = PlatformSettings::aiPrimary();

        if (!$primary) {
            return ['ok' => false, 'level' => 'error', 'label' => '❌ Incompleta', 'message' => 'Proveedor, modelo o llave de IA sin configurar (ni en el panel ni en el .env).'];
        }

        return self::withConnection(
            PlatformSettings::aiConnection(),
            "{$primary->provider} / {$primary->model} (fuente: " . self::sourceLabel($primary->source) . ')',
            'Probar IA',
        );
    }

    public static function sourceLabel(string $source): string
    {
        return match ($source) {
            PlatformSettings::SOURCE_PANEL => 'panel',
            PlatformSettings::SOURCE_ENV => '.env del servidor',
            default => 'sin configurar',
        };
    }

    protected function checkQueueHealth(): array
    {
        $pending = DB::table('jobs')->count();
        $failed = DB::table('failed_jobs')->count();

        $oldestPendingCreatedAt = DB::table('jobs')->min('created_at');
        $oldestPendingAgeMinutes = $oldestPendingCreatedAt
            ? Carbon::createFromTimestamp($oldestPendingCreatedAt)->diffInMinutes(now())
            : null;

        // Si el job pendiente más antiguo lleva más de 5 minutos esperando,
        // lo más probable es que el worker no esté corriendo.
        $stalled = $oldestPendingAgeMinutes !== null && $oldestPendingAgeMinutes > 5;

        return [
            'pending' => $pending,
            'failed' => $failed,
            'oldestPendingAgeMinutes' => $oldestPendingAgeMinutes,
            'stalled' => $stalled,
        ];
    }

    /**
     * delivery_status guarda el ÚLTIMO estado que reportó Meta para cada
     * mensaje (sent -> delivered -> read se van SOBRESCRIBIENDO). Por eso
     * esto NO es un embudo acumulado ("de los enviados, cuántos llegaron a
     * entregados") sino una foto del estado FINAL de cada mensaje: un
     * mensaje que llegó a "leído" ya no cuenta como "entregado" ni
     * "enviado", cuenta solo en "leído".
     */
    protected function checkRecentDeliveries(): array
    {
        $since = now()->subDay();

        $outboundRoles = ['assistant', 'system'];

        $withWamid = WhatsAppMessage::where('created_at', '>=', $since)->whereNotNull('wamid');

        $total = (clone $withWamid)->count();

        $counts = (clone $withWamid)
            ->selectRaw('delivery_status, count(*) as total')
            ->groupBy('delivery_status')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->delivery_status ?? 'awaiting' => $row->total]);

        // Mensajes que ni siquiera lograron generar un wamid: la llamada a la
        // API de Meta falló por completo (token inválido, timeout, etc.) —
        // hoy invisibles en los contadores de arriba porque nunca llegan a
        // tener delivery_status.
        $apiSendFailures = WhatsAppMessage::where('created_at', '>=', $since)
            ->whereIn('role', $outboundRoles)
            ->whereNull('wamid')
            ->count();

        return [
            'total' => $total,
            'read' => (int) ($counts['read'] ?? 0),
            'deliveredOnly' => (int) ($counts['delivered'] ?? 0),
            'sentOnly' => (int) ($counts['sent'] ?? 0),
            'awaitingStatus' => (int) ($counts['awaiting'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
            'apiSendFailures' => $apiSendFailures,
        ];
    }

    protected function recentFailures()
    {
        $metaRejected = WhatsAppMessage::where('delivery_status', 'failed')
            ->where('created_at', '>=', now()->subDays(2))
            ->get(['id', 'store_id', 'customer_phone', 'content', 'delivery_error', 'created_at'])
            ->map(fn ($m) => [
                'tipo' => 'Rechazado por Meta',
                'store_id' => $m->store_id,
                'customer_phone' => $m->customer_phone,
                'content' => $m->content,
                'reason' => $this->formatMetaError($m->delivery_error),
                'created_at' => $m->created_at,
            ]);

        $apiFailed = WhatsAppMessage::whereIn('role', ['assistant', 'system'])
            ->whereNull('wamid')
            ->where('created_at', '>=', now()->subDays(2))
            ->get(['id', 'store_id', 'customer_phone', 'content', 'created_at'])
            ->map(fn ($m) => [
                'tipo' => 'Fallo al enviar (API)',
                'store_id' => $m->store_id,
                'customer_phone' => $m->customer_phone,
                'content' => $m->content,
                'reason' => 'La llamada a la API de Meta no llegó a completarse — revisar logs.',
                'created_at' => $m->created_at,
            ]);

        $storeNames = \App\Models\Store::pluck('name', 'id');

        return $metaRejected->concat($apiFailed)
            ->sortByDesc('created_at')
            ->take(10)
            ->map(fn ($row) => array_merge($row, [
                'store_name' => $storeNames[$row['store_id']] ?? "#{$row['store_id']}",
            ]));
    }

    protected function formatMetaError(?string $deliveryError): string
    {
        $decoded = json_decode($deliveryError ?? '[]', true);

        return $decoded[0]['title'] ?? $decoded[0]['message'] ?? ($deliveryError ?? 'Motivo desconocido');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')
                ->label('Actualizar')
                ->icon('heroicon-m-arrow-path')
                ->action(fn () => Notification::make()->title('Actualizado')->success()->send()),
        ];
    }
}
