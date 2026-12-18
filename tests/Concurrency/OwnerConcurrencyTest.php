<?php

/*
 * Módulo del propietario sobre MariaDB REAL (REPEATABLE READ, InnoDB), con
 * procesos PHP independientes (worker.php):
 * - el mismo recordatorio enviado a la vez por dos procesos (job diferido y
 *   recuperación del worker) → un solo mensaje;
 * - cancelar o desvincular mientras se envía → o se envía antes, o no se
 *   envía nunca; jamás las dos cosas;
 * - la misma propuesta confirmada a la vez dos veces → un solo registro;
 * - el mismo mensaje de WhatsApp procesado a la vez → una sola propuesta;
 * - dos correcciones de la misma revisión → una sola se aplica.
 *
 * Meta está falseada en los workers (Http::fake): nada de esto prueba la
 * integración real con WhatsApp. Solo corre con CONCURRENCY_DB_HOST.
 */

use App\Models\Contact;
use App\Models\OwnerActivityEvent;
use App\Models\OwnerDraft;
use App\Models\OwnerReminder;
use App\Models\OwnerVehicle;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSession;
use App\Services\Identity\IdentityService;
use App\Services\Owner\OwnerDraftService;
use App\Services\Owner\OwnerVehicleService;
use App\Services\Registration\RegistrantNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';

uses(Tests\TestCase::class)->group('mariadb');

const OC_OWNER = '573207770001';

afterEach(fn () => ccCleanup());

beforeEach(function () {
    ccFreshDatabase();

    $this->owner = app(IdentityService::class)->registerOwner(OC_OWNER);
    app(OwnerVehicleService::class)->link($this->owner, 'ABC123', 'cc-link');
    $this->vehicle = Vehicle::where('plate', 'ABC123')->sole();
    WhatsAppSession::touchInbound(OC_OWNER);                      // ventana de 24 h: texto libre
});

function ocDraft(Contact $owner, string $kind): OwnerDraft
{
    $draft = new OwnerDraft();
    $draft->forceFill([
        'contact_id' => $owner->id, 'kind' => $kind, 'status' => OwnerDraft::CONFIRMED, 'data' => [],
        'nonce' => Str::random(12), 'source_message_id' => 'wamid.oc.' . uniqid('', true), 'expires_at' => now(),
    ])->save();

    return $draft;
}

/** Recordatorio activo ya vencido (como lo dejaría la programación), sin job. */
function ocDueReminder(string $title = 'Cambio de aceite'): OwnerReminder
{
    return OwnerReminder::forceCreate([
        'contact_id' => test()->owner->id, 'vehicle_id' => test()->vehicle->id,
        'owner_draft_id' => ocDraft(test()->owner, OwnerDraft::KIND_CREATE_REMINDER)->id,
        'title' => $title, 'due_date' => now()->format('Y-m-d'), 'status' => OwnerReminder::ACTIVE,
        'version' => 1, 'scheduled_for' => now()->subMinute(),
    ]);
}

function ocDeliveries(): int
{
    return WhatsAppMessage::where('customer_phone', OC_OWNER)->where('role', 'assistant')->where('content', 'like', '%Recordatorio de mantenimiento%')->count();
}

it('dos procesos que esperan a la vez el bloqueo para enviar el mismo recordatorio: un solo mensaje', function () {
    $reminder = ocDueReminder();

    DB::beginTransaction();
    OwnerReminder::lockForUpdate()->find($reminder->id);
    $p1 = ccWorker('owner_send', ['reminder_id' => $reminder->id, 'version' => 1]);
    $p2 = ccWorker('owner_send', ['reminder_id' => $reminder->id, 'version' => 1]);
    ccAwaitLockWait($p1, count: 2);
    DB::commit();

    [$a, $b] = [ccResult($p1), ccResult($p2)];
    $codes = [$a['code'], $b['code']];
    sort($codes);

    expect($codes)->toBe([RegistrantNotifier::SENT_TEXT, 'stale'])
        ->and($a['http'] + $b['http'])->toBe(1)
        ->and(ocDeliveries())->toBe(1)
        ->and($reminder->fresh()->only(['status', 'delivery_outcome', 'delivery_attempts']))
        ->toBe(['status' => OwnerReminder::SENT, 'delivery_outcome' => RegistrantNotifier::SENT_TEXT, 'delivery_attempts' => 1]);
});

it('carrera libre repetida: job diferido y recuperación del worker envían el mismo recordatorio una sola vez', function () {
    foreach (range(1, 5) as $i) {
        $reminder = ocDueReminder("Aceite {$i}");
        [$job, $recovery] = ccRace('owner_send', ['reminder_id' => $reminder->id, 'version' => 1], [], 'owner_recover');

        expect($job['http'] + $recovery['http'])->toBe(1, "vuelta {$i}: " . json_encode([$job, $recovery]))
            ->and($reminder->fresh()->status)->toBe(OwnerReminder::SENT);
    }

    expect(ocDeliveries())->toBe(5);
});

it('cancelar mientras se envía: o se envía antes y la cancelación se rechaza, o se cancela y no se envía (×5)', function () {
    foreach (range(1, 5) as $i) {
        $reminder = ocDueReminder("Frenos {$i}");
        [$send, $cancel] = ccRace('owner_send', ['reminder_id' => $reminder->id, 'version' => 1], ['owner_id' => $this->owner->id, 'reminder_id' => $reminder->id, 'version' => 1], 'owner_cancel');
        $status = $reminder->fresh()->status;

        expect([$send['code'], $cancel['code'], $status, $send['http']])->toBeIn([
            [RegistrantNotifier::SENT_TEXT, 'closed', OwnerReminder::SENT, 1],
            ['stale', 'cancelled', OwnerReminder::CANCELLED, 0],
        ]);
    }
});

it('desvincular mientras se envía: o se envía antes de desvincular, o queda suspendido sin envío (×5)', function () {
    foreach (range(1, 5) as $i) {
        app(OwnerVehicleService::class)->link($this->owner, 'ABC123', "cc-relink-{$i}");
        $reminder = ocDueReminder("Correa {$i}");
        [$send, $unlink] = ccRace('owner_send', ['reminder_id' => $reminder->id, 'version' => 1], ['owner_id' => $this->owner->id, 'plate' => 'ABC123'], 'owner_unlink');
        $fresh = $reminder->fresh();

        expect($unlink['code'] ?? null)->toBe('unlinked', "vuelta {$i}: " . json_encode([$send, $unlink]))
            ->and([$send['code'] ?? null, $fresh->status, $send['http'] ?? null])->toBeIn([
                [RegistrantNotifier::SENT_TEXT, OwnerReminder::SENT, 1],
                ['stale', OwnerReminder::PAUSED, 0],
            ], "vuelta {$i}: " . json_encode([$send, $unlink, $fresh->only(['status', 'delivery_outcome'])]));
    }
});

it('un envío que espera tras una desvinculación en curso no envía al confirmarse ésta', function () {
    $reminder = ocDueReminder();

    DB::beginTransaction();
    app(OwnerVehicleService::class)->unlink($this->owner, 'ABC123', 'cc-unlink');   // bloquea el recordatorio y lo suspende
    $p = ccWorker('owner_send', ['reminder_id' => $reminder->id, 'version' => 1]);
    ccAwaitLockWait($p);
    DB::commit();

    expect(ccResult($p))->toBe(['code' => 'stale', 'http' => 0])
        ->and($reminder->fresh()->status)->toBe(OwnerReminder::PAUSED)
        ->and(OwnerVehicle::sole()->status)->toBe(OwnerVehicle::REMOVED)
        ->and(ocDeliveries())->toBe(0);
});

it('la misma propuesta confirmada a la vez dos veces crea un solo registro', function () {
    $draft = app(OwnerDraftService::class)->propose($this->owner, OwnerDraft::KIND_CREATE_RECORD, [
        'plate' => 'ABC123',
        'record' => ['event_type' => 'maintenance', 'event_date' => now()->subDay()->format('Y-m-d'), 'description' => 'Cambio de aceite'],
    ], 'wamid.oc.record');
    $button = "own:ok:{$draft->id}:{$draft->nonce}";

    DB::beginTransaction();
    OwnerDraft::lockForUpdate()->find($draft->id);
    $p1 = ccWorker('owner_decide', ['owner_id' => $this->owner->id, 'button' => $button, 'wamid' => 'wamid.press.1']);
    $p2 = ccWorker('owner_decide', ['owner_id' => $this->owner->id, 'button' => $button, 'wamid' => 'wamid.press.2']);
    ccAwaitLockWait($p1, count: 2);
    DB::commit();

    $codes = [ccResult($p1)['code'], ccResult($p2)['code']];
    sort($codes);

    expect($codes)->toBe(['Eso ya se guardó: no se repitió.', 'applied'])
        ->and(VehicleMaintenanceRecord::count())->toBe(1)
        ->and(OwnerActivityEvent::where('subject_type', 'maintenance_record')->where('action', 'created')->count())->toBe(1);
});

it('el mismo mensaje de WhatsApp procesado a la vez deja una sola propuesta, sin error de índice único', function () {
    $args = ['owner_id' => $this->owner->id, 'kind' => OwnerDraft::KIND_LINK_VEHICLE, 'data' => ['plate' => 'DEF456'], 'message_id' => 'wamid.oc.same'];

    DB::beginTransaction();
    Contact::lockForUpdate()->find($this->owner->id);
    $p1 = ccWorker('owner_propose', $args);
    $p2 = ccWorker('owner_propose', $args);
    ccAwaitLockWait($p1, count: 2);
    DB::commit();

    [$a, $b] = [ccResult($p1), ccResult($p2)];

    expect($a)->not->toHaveKey('exception')->and($b)->not->toHaveKey('exception')
        ->and($a['draft_id'])->toBe($b['draft_id'])
        ->and(OwnerDraft::where('source_message_id', 'wamid.oc.same')->count())->toBe(1);
});

it('carrera libre: dos mensajes distintos con propuestas del mismo tipo dejan una sola vista previa vigente (×5)', function () {
    foreach (range(1, 5) as $i) {
        [$a, $b] = ccRace('owner_propose',
            ['owner_id' => $this->owner->id, 'kind' => OwnerDraft::KIND_LINK_VEHICLE, 'data' => ['plate' => 'DEF456'], 'message_id' => "wamid.oc.a{$i}"],
            ['owner_id' => $this->owner->id, 'kind' => OwnerDraft::KIND_LINK_VEHICLE, 'data' => ['plate' => 'GHI789'], 'message_id' => "wamid.oc.b{$i}"],
        );

        expect($a)->not->toHaveKey('exception')->and($b)->not->toHaveKey('exception')
            ->and(OwnerDraft::where('kind', OwnerDraft::KIND_LINK_VEHICLE)->where('status', OwnerDraft::PROPOSED)->count())->toBe(1, "vuelta {$i}");
    }
});

it('dos correcciones de la misma revisión de un registro a la vez: se aplica una y la otra queda desactualizada (×5)', function () {
    $record = VehicleMaintenanceRecord::forceCreate([
        'contact_id' => $this->owner->id, 'vehicle_id' => $this->vehicle->id,
        'owner_draft_id' => ocDraft($this->owner, OwnerDraft::KIND_CREATE_RECORD)->id,
        'event_type' => 'maintenance', 'event_date' => now()->subDay()->format('Y-m-d'), 'description' => 'Aceite',
        'source' => VehicleMaintenanceRecord::SOURCE_OWNER_REPORTED, 'verification_status' => VehicleMaintenanceRecord::UNVERIFIED, 'revision' => 1,
    ]);

    foreach (range(1, 5) as $i) {
        $revision = $record->fresh()->revision;
        [$a, $b] = ccRace('owner_record_update',
            ['owner_id' => $this->owner->id, 'record_id' => $record->id, 'revision' => $revision, 'changes' => ['provider' => "Taller A{$i}"]],
            ['owner_id' => $this->owner->id, 'record_id' => $record->id, 'revision' => $revision, 'changes' => ['provider' => "Taller B{$i}"]],
        );
        $codes = [$a['code'], $b['code']];
        sort($codes);

        expect($codes)->toBe(['stale', 'updated'], "vuelta {$i}: " . json_encode([$a, $b]))
            ->and($record->fresh()->revision)->toBe($revision + 1);
    }

    expect(OwnerActivityEvent::where('subject_type', 'maintenance_record')->where('action', 'updated')->count())->toBe(5);
});

it('dos pasadas simultáneas del gancho del worker (caché de base de datos): corre una sola y el vencido se envía una vez (×5)', function () {
    foreach (range(1, 5) as $i) {
        DB::table('cache')->delete();                               // nuevo intervalo
        $reminder = ocDueReminder("Llantas {$i}");
        [$a, $b] = ccRace('owner_recover_worker', [], []);
        $codes = [$a['code'] ?? null, $b['code'] ?? null];
        sort($codes);

        expect($codes)->toBe(['ran', 'skipped'], "vuelta {$i}: " . json_encode([$a, $b]))
            ->and($a['http'] + $b['http'])->toBe(1)
            ->and($reminder->fresh()->status)->toBe(OwnerReminder::SENT);
    }
});

it('registrar un kilometraje que alcanza un recordatorio mientras éste se envía por fecha: un solo aviso, sin interbloqueo (×5)', function () {
    foreach (range(1, 5) as $i) {
        $reminder = ocDueReminder("Correa km {$i}");
        $reminder->forceFill(['due_mileage' => 1000])->save();
        $draft = app(OwnerDraftService::class)->propose($this->owner, OwnerDraft::KIND_CREATE_RECORD, [
            'plate' => 'ABC123',
            'record' => ['event_type' => 'maintenance', 'event_date' => now()->subDay()->format('Y-m-d'), 'description' => "Revisión {$i}", 'mileage' => 2000 + $i],
        ], "wamid.oc.km{$i}");

        [$send, $decide] = ccRace('owner_send', ['reminder_id' => $reminder->id, 'version' => 1],
            ['owner_id' => $this->owner->id, 'button' => "own:ok:{$draft->id}:{$draft->nonce}", 'wamid' => "wamid.press.km{$i}"], 'owner_decide');
        $fresh = $reminder->fresh();

        expect($decide['code'] ?? null)->toBe('applied', "vuelta {$i}: " . json_encode([$send, $decide]))
            ->and([$send['code'] ?? null, $fresh->status, $fresh->delivery_outcome, $send['http'] ?? null])->toBeIn([
                [RegistrantNotifier::SENT_TEXT, OwnerReminder::SENT, RegistrantNotifier::SENT_TEXT, 1],
                ['stale', OwnerReminder::SENT, 'mileage_reached_in_chat', 0],
            ], "vuelta {$i}: " . json_encode([$send, $decide]));
    }

    expect(VehicleMaintenanceRecord::count())->toBe(5);
});
