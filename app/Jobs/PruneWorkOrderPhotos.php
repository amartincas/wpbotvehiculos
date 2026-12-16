<?php

namespace App\Jobs;

use App\Services\Workshop\WorkOrderPhotoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Vence las fotos pendientes antiguas (WorkOrderPhotoService::pruneExpired).
 *
 * El proyecto no tiene tareas programadas (el hosting solo ejecuta la cola
 * por cron): se encola, como mucho una vez cada PERIOD_HOURS, al recibir
 * una foto. También existe el comando `workshop:prune-photos` para
 * ejecutarlo a mano o desde un cron propio.
 */
class PruneWorkOrderPhotos implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const PERIOD_HOURS = 6;

    public int $tries = 1;

    public static function dispatchIfDue(): void
    {
        if (Cache::add('workshop-photos:prune-due', true, now()->addHours(self::PERIOD_HOURS))) {
            self::dispatch();
        }
    }

    public function handle(WorkOrderPhotoService $photos): void
    {
        $photos->pruneExpired();
    }
}
