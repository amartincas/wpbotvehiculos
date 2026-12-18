<?php

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Agente conversacional: proveedor primario con fallback (config/ai.php).
        $this->app->bind(
            \App\Services\AI\Providers\AIProviderInterface::class,
            fn () => \App\Services\AI\Providers\AIProviderFactory::make()
        );

        // Suscripción de propietarios (modo subscription): todavía no hay
        // planes, así que nadie tiene una suscripción verificable.
        $this->app->bind(
            \App\Services\Owner\OwnerEntitlements::class,
            \App\Services\Owner\NoOwnerSubscriptions::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Recordatorios del propietario: el worker existente (queue:work del
        // runner del servidor) recupera en cada ciclo los vencidos sin enviar.
        // Sin cron ni scheduler nuevos; la cola no es la única garantía.
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Queue\Events\Looping::class,
            function (): void {
                app(\App\Services\Owner\OwnerReminderService::class)->recoverFromWorker();
            }
        );

        
        Schema::defaultStringLength(191);

        if (app()->environment('production') || env('FORCE_HTTPS')) {
            URL::forceScheme('https');
        }

        $this->configureDefaults();

        // Los workers de cola son procesos de larga vida: se descarta la
        // configuración de plataforma memoizada antes de cada job para que
        // un cambio guardado desde el panel (WhatsApp/IA) se aplique en el
        // siguiente job sin reiniciar el worker.
        \Illuminate\Support\Facades\Queue::before(
            fn () => \App\Models\WhatsAppPlatformSetting::flushCache()
        );

        // Register Livewire components
        Livewire::component('whats-app-chat-center', \App\Livewire\WhatsAppChatCenter::class);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
