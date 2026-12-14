<?php

namespace App\Jobs;

use App\Services\Registration\RegistrantNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Un intento de entrega de un aviso al responsable. Un solo intento por job
 * (como SendWorkOrderReport): los reintentos los programa el servicio con un
 * job nuevo y diferido, solo ante fallos en los que Meta NO aceptó el mensaje.
 */
class SendRegistrantNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public int $notificationId) {}

    public function handle(RegistrantNotificationService $service): void
    {
        $service->attempt($this->notificationId);
    }
}
