<?php

/*
 * Worker de las pruebas de concurrencia: un proceso PHP INDEPENDIENTE con
 * su propia conexión a la MariaDB de pruebas. Uso:
 *   php worker.php <acción> '<json>'
 * Imprime una línea JSON con el resultado.
 */

use App\Jobs\SendWorkOrderReport;
use App\Models\ContactConsent;
use App\Models\StoreManager;
use App\Models\WorkOrder;
use App\Models\WorkOrderReportDelivery;
use App\Services\Identity\ConsentService;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderReportService;
use Illuminate\Support\Facades\Http;
use Tests\Concurrency\ConcurrencyDb;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

ConcurrencyDb::configure();

[$action, $json] = [$argv[1], $argv[2] ?? '{}'];
$args = json_decode($json, true);

// Barrera opcional: espera a que la prueba cree el archivo (arranque simultáneo).
if (!empty($args['barrier'])) {
    touch($args['barrier'] . '.' . ($args['tag'] ?? getmypid()));
    $until = microtime(true) + 20;
    while (!file_exists($args['barrier']) && microtime(true) < $until) {
        usleep(2000);
    }
}

Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.worker.' . uniqid('', true)]]])]);

try {
    $output = match ($action) {
        'request' => (function () use ($args) {
            $order = WorkOrder::withoutGlobalScope('store')->findOrFail($args['order_id']);
            $actor = WorkOrderActor::whatsapp(StoreManager::with('store')->findOrFail($args['manager_id']));
            $result = app(WorkOrderReportService::class)->request($order, $actor, $args['mode'] ?? WorkOrderReportService::MODE_SEND, $args['key'] ?? null);

            return ['code' => $result->code, 'delivery_id' => $result->delivery?->id];
        })(),
        'revoke' => (function () use ($args) {
            $consent = app(ConsentService::class)->revoke($args['phone'], ContactConsent::PURPOSE_WORK_NOTIFICATIONS, ContactConsent::SOURCE_WHATSAPP);

            return ['consent_id' => $consent->id, 'created_at' => $consent->created_at?->format('Y-m-d H:i:s.u')];
        })(),
        'gate' => (function () use ($args) {
            app()->call([new SendWorkOrderReport($args['delivery_id']), 'gateAndSend']);
            $delivery = WorkOrderReportDelivery::withoutGlobalScope('store')->find($args['delivery_id']);

            return ['status' => $delivery->status, 'error_code' => $delivery->error_code, 'attempted_at' => $delivery->attempted_at?->format('Y-m-d H:i:s'), 'http' => count(Http::recorded())];
        })(),
        'approve' => (function () use ($args) {
            $actor = WorkOrderActor::whatsapp(StoreManager::with('store')->findOrFail($args['manager_id']));
            $draft = \App\Models\WorkOrderDraft::withoutGlobalScope('store')->findOrFail($args['draft_id']);
            $decision = app(\App\Services\Workshop\WorkOrderDraftService::class)->approve($draft, (int) $args['version'], $actor, (bool) ($args['open_another'] ?? false));

            return ['code' => $decision->code, 'order_id' => $decision->order?->id];
        })(),
        'register' => (function () use ($args) {
            $actor = WorkOrderActor::whatsapp(StoreManager::with('store')->findOrFail($args['manager_id']))->withReference($args['reference']);
            $result = app(\App\Services\Workshop\WorkOrderService::class)->register($actor, $args['input']);

            return ['created' => $result->created, 'order_id' => $result->order->id];
        })(),
        'finalize' => (function () use ($args) {
            $actor = WorkOrderActor::whatsapp(StoreManager::with('store')->findOrFail($args['manager_id']));
            $order = WorkOrder::withoutGlobalScope('store')->findOrFail($args['order_id']);
            $result = app(\App\Services\Workshop\WorkOrderService::class)->finalize($order, $actor, $args['revision'] ?? null);

            return ['already' => $result->alreadyFinalized, 'revision' => $result->order->revision, 'finalized_by' => $result->order->finalized_by_store_manager_id];
        })(),
        'amend_confirm' => (function () use ($args) {
            $actor = WorkOrderActor::whatsapp(StoreManager::with('store')->findOrFail($args['manager_id']));
            $draft = \App\Models\WorkOrderDraft::withoutGlobalScope('store')->findOrFail($args['draft_id']);

            try {
                $result = app(\App\Services\Workshop\WorkOrderAmendmentService::class)->confirm($draft, (int) $args['version'], $actor);
            } catch (\App\Services\Workshop\WorkOrderException $e) {
                return ['code' => $e->errorCode];
            }

            return ['code' => $result['applied'] ? 'applied' : 'already_applied', 'revision' => $result['order']->revision];
        })(),
        'finalize_safe' => (function () use ($args) {
            $actor = WorkOrderActor::whatsapp(StoreManager::with('store')->findOrFail($args['manager_id']));
            $order = WorkOrder::withoutGlobalScope('store')->findOrFail($args['order_id']);

            try {
                $result = app(\App\Services\Workshop\WorkOrderService::class)->finalize($order, $actor, $args['revision'] ?? null);
            } catch (\App\Services\Workshop\WorkOrderException $e) {
                return ['code' => $e->errorCode];
            }

            return ['code' => $result->alreadyFinalized ? 'already_finalized' : 'finalized', 'revision' => $result->order->revision];
        })(),
        'photo_attach' => (function () use ($args) {
            $manager = StoreManager::with('store')->findOrFail($args['manager_id']);

            try {
                $result = app(\App\Services\Workshop\WorkOrderPhotoService::class)->attach((int) $args['photo_id'], (int) $args['order_id'], $args['scope'] ?? 'b', $manager);
            } catch (\App\Services\Workshop\WorkOrderException $e) {
                return ['code' => $e->errorCode];
            }

            return ['code' => 'attached', 'photos' => $result['photos']->pluck('id')->all(), 'order_id' => $result['order']->id];
        })(),
        'photo_detach' => (function () use ($args) {
            $manager = StoreManager::with('store')->findOrFail($args['manager_id']);

            try {
                app(\App\Services\Workshop\WorkOrderPhotoService::class)->detach((int) $args['photo_id'], (int) $args['order_id'], $manager);
            } catch (\App\Services\Workshop\WorkOrderException $e) {
                return ['code' => $e->errorCode];
            }

            return ['code' => 'detached'];
        })(),
        'photo_prune' => (function () {
            return ['code' => 'pruned', 'expired' => app(\App\Services\Workshop\WorkOrderPhotoService::class)->pruneExpired()];
        })(),
        'photo_receive' => (function () use ($args) {
            $manager = StoreManager::with('store')->findOrFail($args['manager_id']);

            try {
                $photo = app(\App\Services\Workshop\WorkOrderPhotoService::class)->receive($manager->store, $manager, $manager->phone, $args['wamid'], 'mid1', $args['caption'] ?? null, 'image/png', 68, 'work_order_photos/x.png')['photo'];
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                return ['code' => 'duplicate'];
            }

            return ['code' => 'stored', 'photo_id' => $photo->id];
        })(),
        // ── Módulo del propietario ──
        'owner_send' => (function () use ($args) {
            $outcome = app(\App\Services\Owner\OwnerReminderService::class)->sendDue((int) $args['reminder_id'], (int) $args['version']);

            return ['code' => $outcome, 'http' => count(Http::recorded())];
        })(),
        // La recuperación solo despacha: con la cola sync el job corre aquí mismo, como en el worker.
        'owner_recover' => (function () {
            config(['queue.default' => 'sync']);
            $ids = app(\App\Services\Owner\OwnerReminderService::class)->recoverDue();

            return ['code' => $ids === [] ? 'none' : 'dispatched', 'http' => count(Http::recorded())];
        })(),
        // Gancho real del worker con la caché de base de datos (compartida entre procesos).
        'owner_recover_worker' => (function () {
            config(['queue.default' => 'sync', 'cache.default' => 'database']);
            $ids = app(\App\Services\Owner\OwnerReminderService::class)->recoverFromWorker();

            return ['code' => $ids === null ? 'skipped' : 'ran', 'http' => count(Http::recorded())];
        })(),
        'owner_cancel' => (function () use ($args) {
            try {
                app(\App\Services\Owner\OwnerReminderService::class)->cancel(\App\Models\Contact::findOrFail($args['owner_id']), (int) $args['reminder_id'], (int) $args['version'], 'cc');
            } catch (\App\Services\Owner\OwnerException $e) {
                return ['code' => $e->errorCode];
            }

            return ['code' => 'cancelled'];
        })(),
        'owner_unlink' => (function () use ($args) {
            try {
                app(\App\Services\Owner\OwnerVehicleService::class)->unlink(\App\Models\Contact::findOrFail($args['owner_id']), $args['plate'], 'cc');
            } catch (\App\Services\Owner\OwnerException $e) {
                return ['code' => $e->errorCode];
            }

            return ['code' => 'unlinked'];
        })(),
        'owner_decide' => (function () use ($args) {
            $reply = app(\App\Services\Owner\OwnerDraftService::class)->decide(\App\Models\Contact::findOrFail($args['owner_id']), \App\Services\Owner\OwnerDraftService::parseButton($args['button']), $args['wamid'] ?? null);

            return ['code' => str_starts_with($reply, '✅') ? 'applied' : $reply];
        })(),
        'owner_propose' => (function () use ($args) {
            $draft = app(\App\Services\Owner\OwnerDraftService::class)->propose(\App\Models\Contact::findOrFail($args['owner_id']), $args['kind'], $args['data'], $args['message_id']);

            return ['code' => $draft->status, 'draft_id' => $draft->id];
        })(),
        'owner_record_update' => (function () use ($args) {
            try {
                $record = app(\App\Services\Owner\MaintenanceRecordService::class)->update(\App\Models\Contact::findOrFail($args['owner_id']), (int) $args['record_id'], (int) $args['revision'], $args['changes'], 'cc');
            } catch (\App\Services\Owner\OwnerException $e) {
                return ['code' => $e->errorCode];
            }

            return ['code' => 'updated', 'revision' => $record->revision];
        })(),
        'migrate' => (function () {
            $code = \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);

            return ['exit' => $code, 'output' => trim(\Illuminate\Support\Facades\Artisan::output())];
        })(),
        // Inserción como la del código anterior a la etapa 2 (no menciona status).
        'legacy_insert' => (function () use ($args) {
            $id = \Illuminate\Support\Facades\DB::table('work_orders')->insertGetId([
                'store_id' => $args['store_id'], 'vehicle_id' => $args['vehicle_id'], 'service_date' => '2026-12-01',
                'source' => 'whatsapp', 'report_status' => 'pending', 'revision' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['inserted' => $id];
        })(),
    };
} catch (Throwable $e) {
    $output = ['exception' => get_class($e), 'message' => $e->getMessage()];
}

echo json_encode($output), PHP_EOL;
