<?php

namespace App\Jobs;

use App\Services\Owner\OwnerReminderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Disparador puntual del envío de un recordatorio por fecha (job diferido en
 * la cola actual; lo procesa el runner del servidor, con hasta un ciclo de
 * retraso). No es la única garantía: si se pierde o falla antes de reclamar
 * el envío, la recuperación del worker (OwnerReminderService::recoverDue) lo
 * envía desde la base de datos. Lleva la versión con la que se programó: si
 * el recordatorio cambió, se desactivó, se canceló o ya se envió, no hace
 * nada. tries=1: los reintentos los decide sendDue según la respuesta de Meta.
 */
class SendOwnerReminder implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /**
     * Unicidad (candado de caché) mientras espera en la cola: la recuperación
     * del worker no encola otro igual. Caduca a los 5 min por si el job se
     * pierde sin ejecutarse. No es la garantía contra duplicados (lo es el
     * bloqueo de la fila en sendDue); solo evita trabajo repetido.
     */
    public int $uniqueFor = 300;

    public function uniqueId(): string
    {
        return "{$this->reminderId}:{$this->version}";
    }

    public function __construct(
        public int $reminderId,
        public int $version,
    ) {}

    public function handle(OwnerReminderService $reminders): void
    {
        $reminders->sendDue($this->reminderId, $this->version);
    }
}
