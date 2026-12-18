<?php

/*
 * Módulo del propietario: registros externos, historial unificado y
 * recordatorios. La IA está guionada y Meta falseada: se verifica el backend
 * (confirmación, autorización, idempotencia, trazabilidad), no la
 * interpretación del modelo real.
 */

use App\Jobs\SendOwnerReminder;
use App\Models\ContactConsent;
use App\Models\OwnerActivityEvent;
use App\Models\OwnerDraft;
use App\Models\OwnerReminder;
use App\Models\VehicleMaintenanceRecord;
use App\Models\WhatsAppSession;
use App\Models\WorkOrder;
use App\Services\AI\Tools\OwnerTools;
use App\Services\Owner\OwnerReminderService;
use App\Services\Owner\OwnerRegistrationService;
use App\Services\Registration\RegistrantNotifier;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/helpers.php';

const OR_OWNER = '573202220001';
const OR_OTHER = '573202220002';

beforeEach(function () {
    ownFakeMeta();
    $this->mechanic = ownWorkshop('Taller Uno', '573102220001');
    $this->owner = ownRegister(OR_OWNER);
    ownLink($this->owner, 'ABC123');
});

/** Propone por la IA guionada y devuelve el resultado de la tool. */
function orPropose(string $phone, string $tool, array $args, ?string $wamid = null): array
{
    return ownResults(ownSay($phone, 'mensaje', [ownTool($tool, $args), ownText('ok')], $wamid))[0];
}

function orRecordArgs(array $extra = []): array
{
    return $extra + ['plate' => 'ABC123', 'event_type' => 'maintenance', 'event_date' => now(config('owners.timezone'))->subDay()->format('Y-m-d'), 'description' => 'Cambio de aceite'];
}

function orFuture(int $days = 10): string
{
    return now(config('owners.timezone'))->addDays($days)->format('Y-m-d');
}

/** Recordatorio por fecha creado y confirmado por el propietario (vía botón). */
function orDateReminder(int $days, string $title = 'Revisar frenos'): OwnerReminder
{
    orPropose(OR_OWNER, OwnerTools::PROPOSE_REMINDER, ['plate' => 'ABC123', 'title' => $title, 'due_date' => orFuture($days)]);
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));

    return OwnerReminder::latest('id')->firstOrFail();
}

/** Sustituye la respuesta falseada de Meta (y reinicia lo registrado). */
function orMetaReplies(callable $responder): void
{
    Http::swap(new \Illuminate\Http\Client\Factory(app('events')));
    Http::fake($responder);
}

// ── 8. Mantenimiento externo conversacional ─────────────────────────────

it('8. un mantenimiento externo se registra tras la vista previa como owner_reported y unverified', function () {
    $result = orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['provider' => 'Lubricentro El Sol', 'mileage' => 45000]));

    expect($result['data']['status'])->toBe('preview_pending_confirmation')
        ->and($result['data']['saved'])->toBeFalse()
        ->and(ownBody(ownLastSent(OR_OWNER)))->toContain('Cambio de aceite')->toContain('Lubricentro El Sol')
        ->and(ownButtons(OR_OWNER))->toHaveCount(2);

    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    $record = VehicleMaintenanceRecord::sole();

    expect($record->source)->toBe(VehicleMaintenanceRecord::SOURCE_OWNER_REPORTED)
        ->and($record->verification_status)->toBe(VehicleMaintenanceRecord::UNVERIFIED)
        ->and($record->event_type)->toBe('maintenance')
        ->and($record->provider)->toBe('Lubricentro El Sol')
        ->and($record->mileage)->toBe(45000)
        ->and($record->contact_id)->toBe($this->owner->id)
        ->and(ownBody(ownLastSent(OR_OWNER)))->toContain("Registro #{$record->id} guardado")->toContain('no verificado');
});

// ── 9. Compra de repuesto ───────────────────────────────────────────────

it('9. una compra de repuesto guarda proveedor y valor', function () {
    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['event_type' => 'part_purchase', 'description' => 'Batería 12V', 'provider' => 'Almacén Repuestos Y', 'amount' => 350000]));
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    $record = VehicleMaintenanceRecord::sole();

    expect($record->event_type)->toBe('part_purchase')
        ->and($record->typeLabel())->toBe(VehicleMaintenanceRecord::TYPES['part_purchase'])
        ->and($record->provider)->toBe('Almacén Repuestos Y')
        ->and((float) $record->amount)->toBe(350000.0);
});

// ── 10. Confirmación antes de guardar ───────────────────────────────────

it('10. nada se guarda antes de «Confirmar»; «Cancelar» y la vista previa vencida no guardan', function () {
    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs());
    expect(VehicleMaintenanceRecord::count())->toBe(0);

    // Cancelar
    ownPress(OR_OWNER, str_replace('own:ok:', 'own:no:', ownConfirmButton(OR_OWNER)));
    expect(VehicleMaintenanceRecord::count())->toBe(0)
        ->and(ownBody(ownLastSent(OR_OWNER)))->toBe('Cancelado. No se guardó nada.');

    // Vencida
    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['description' => 'Otra cosa']));
    $button = ownConfirmButton(OR_OWNER);
    $this->travel((int) config('owners.draft_ttl_minutes') + 1)->minutes();
    ownPress(OR_OWNER, $button);

    expect(VehicleMaintenanceRecord::count())->toBe(0)
        ->and(OwnerDraft::latest('id')->first()->status)->toBe(OwnerDraft::EXPIRED)
        ->and(ownBody(ownLastSent(OR_OWNER)))->toContain('venció');

    // Una propuesta nueva deja sin efecto la anterior del mismo tipo.
    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['description' => 'Primera']));
    $first = ownConfirmButton(OR_OWNER);
    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['description' => 'Segunda']));
    ownPress(OR_OWNER, $first);

    expect(VehicleMaintenanceRecord::count())->toBe(0);
});

// ── 11. Datos opcionales e incompletos ──────────────────────────────────

it('11. faltan imprescindibles → missing_fields; los opcionales quedan nulos; los inválidos se rechazan', function () {
    $missing = orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, ['plate' => 'ABC123', 'description' => 'Pastillas']);
    $future = orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['event_date' => orFuture()]));
    $badType = orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['event_type' => 'lavado']));
    $notLinked = orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['plate' => 'ZZZ999']));

    expect($missing['error']['code'])->toBe('missing_fields')
        ->and($missing['error']['details'] ?? $missing['error']['errors'] ?? [])->toContain('event_type', 'event_date')
        ->and($future['error']['code'])->toBe('invalid_data')
        ->and($badType['error']['code'])->toBe('invalid_data')
        ->and($notLinked['error']['code'])->toBe('not_linked')
        ->and(OwnerDraft::count())->toBe(0);

    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs());
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    $record = VehicleMaintenanceRecord::sole();

    expect([$record->provider, $record->mileage, $record->amount, $record->notes])->toBe([null, null, null, null]);
});

// ── 12. Corrección y eliminación ────────────────────────────────────────

it('12. corregir y eliminar sus registros: confirmación, revisión, trazabilidad y rechazo de vistas previas obsoletas', function () {
    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['amount' => 100000]));
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    $record = VehicleMaintenanceRecord::sole();

    // Dos correcciones en vuelo: solo vale la primera confirmada; la otra queda obsoleta.
    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD_CORRECTION, ['record_id' => $record->id, 'amount' => 120000]);
    $fix = ownConfirmButton(OR_OWNER);
    expect($record->fresh()->amount)->toEqual('100000.00');
    ownPress(OR_OWNER, $fix);

    expect((float) $record->fresh()->amount)->toBe(120000.0)
        ->and($record->fresh()->revision)->toBe(2);

    $noChange = orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD_CORRECTION, ['record_id' => $record->id, 'amount' => 120000]);
    expect($noChange['error']['code'])->toBe('no_changes');

    // Vista previa de eliminación hecha sobre la revisión 2, luego otra corrección → la eliminación queda obsoleta.
    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD_DELETION, ['record_id' => $record->id]);
    $delete = ownConfirmButton(OR_OWNER);
    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD_CORRECTION, ['record_id' => $record->id, 'provider' => 'Taller Z']);
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    ownPress(OR_OWNER, $delete);

    expect($record->fresh()->deleted_at)->toBeNull()
        ->and(ownBody(ownLastSent(OR_OWNER)))->toContain('cambió después de esta vista previa');

    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD_DELETION, ['record_id' => $record->id]);
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));

    $events = OwnerActivityEvent::where('subject_type', 'maintenance_record')->where('subject_id', $record->id)->orderBy('id')->get();
    $history = orPropose(OR_OWNER, OwnerTools::GET_MY_HISTORY, []);

    expect($record->fresh()->deleted_at)->not->toBeNull()
        ->and(VehicleMaintenanceRecord::withoutGlobalScopes()->count())->toBe(1)       // eliminación lógica
        ->and($events->pluck('action')->all())->toBe(['created', 'updated', 'updated', 'deleted'])
        ->and($events[1]->details['before']['amount'])->toEqual(100000.0)
        ->and($events[1]->details['after']['amount'])->toEqual(120000.0)
        ->and($events->every(fn ($e) => $e->contact_id === $this->owner->id && filled($e->reference)))->toBeTrue()
        ->and($history['data']['count'])->toBe(0);
});

// ── 13. Historial unificado ─────────────────────────────────────────────

it('13. el historial unificado ordena por fecha, distingue la procedencia y suma por separado', function () {
    $tz = config('owners.timezone');
    $order = ownOrder($this->mechanic, 'ABC123', OR_OWNER, ['service_date' => now($tz)->subDays(5)->format('Y-m-d')]);

    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['event_date' => now($tz)->subDays(2)->format('Y-m-d'), 'amount' => 50000]));
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['event_date' => now($tz)->subDays(10)->format('Y-m-d'), 'description' => 'Revisión general', 'event_type' => 'inspection']));
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));

    $all = orPropose(OR_OWNER, OwnerTools::GET_MY_HISTORY, ['plate' => 'ABC123'])['data'];
    $onlyMine = orPropose(OR_OWNER, OwnerTools::GET_MY_HISTORY, ['source' => 'owner_reported'])['data'];
    $page = orPropose(OR_OWNER, OwnerTools::GET_MY_HISTORY, ['limit' => 1, 'offset' => 1])['data'];

    expect(array_column($all['entries'], 'source'))->toBe(['owner_reported', 'workshop', 'owner_reported'])
        ->and($all['entries'][1]['order_id'])->toBe($order->id)
        ->and($all['entries'][1]['source_label'])->toBe('Reportado por el taller Taller Uno')
        ->and($all['entries'][0]['source_label'])->toBe('Registrado por ti (no verificado)')
        ->and($all['entries'][0]['verification'])->toBe('unverified')
        ->and($all['workshop_total_known'])->toEqual(100000)
        ->and($all['owner_total_known'])->toEqual(50000)
        ->and($all['entries_without_amount'])->toBe(1)
        ->and($onlyMine['count'])->toBe(2)
        ->and(array_column($onlyMine['entries'], 'source'))->each->toBe('owner_reported')
        ->and($page['entries'])->toHaveCount(1)
        ->and($page['has_more'])->toBeTrue()
        ->and($page['next_offset'])->toBe(2);
});

// ── 14. Órdenes de taller inmodificables ────────────────────────────────

it('14. el propietario no puede corregir ni eliminar órdenes de talleres', function () {
    $order = ownOrder($this->mechanic, 'ABC123', OR_OWNER);
    $before = $order->fresh()->toArray();

    $fix = orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD_CORRECTION, ['record_id' => $order->id, 'description' => 'otra']);
    $del = orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD_DELETION, ['record_id' => $order->id]);

    expect($fix['error']['code'])->toBe('not_found')
        ->and($fix['error']['message'])->toContain('órdenes de los talleres no se modifican')
        ->and($del['error']['code'])->toBe('not_found')
        ->and(OwnerDraft::count())->toBe(0)
        ->and(WorkOrder::find($order->id)->toArray())->toEqual($before);
});

// ── 15. Recordatorios ───────────────────────────────────────────────────

it('15a. crear un recordatorio por fecha: confirmación y job diferido a la hora configurada', function () {
    Queue::fake();
    $due = orFuture(10);

    $proposal = orPropose(OR_OWNER, OwnerTools::PROPOSE_REMINDER, ['plate' => 'ABC123', 'title' => 'Cambio de aceite', 'due_date' => $due]);
    expect($proposal['data']['saved'])->toBeFalse()->and(OwnerReminder::count())->toBe(0);

    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    $reminder = OwnerReminder::sole();
    $at = app(OwnerReminderService::class)->sendTimeFor($due);

    expect($reminder->status)->toBe(OwnerReminder::ACTIVE)
        ->and($reminder->version)->toBe(1)
        ->and($reminder->scheduled_for->equalTo($at))->toBeTrue()
        ->and($at->setTimezone(config('owners.timezone'))->format('Y-m-d H:i'))->toBe($due . sprintf(' %02d:00', config('owners.reminder_hour')))
        ->and(OwnerActivityEvent::where('subject_type', 'owner_reminder')->pluck('action')->all())->toBe(['created']);

    Queue::assertPushed(SendOwnerReminder::class, fn ($job) => $job->reminderId === $reminder->id && $job->version === 1 && $job->delay->equalTo($at));

    $list = orPropose(OR_OWNER, OwnerTools::LIST_REMINDERS, [])['data']['reminders'];
    expect($list)->toHaveCount(1)->and($list[0]['title'])->toBe('Cambio de aceite')->and($list[0]['due_date'])->toBe($due);

    $past = orPropose(OR_OWNER, OwnerTools::PROPOSE_REMINDER, ['plate' => 'ABC123', 'title' => 'x', 'due_date' => now()->subDays(3)->format('Y-m-d')]);
    expect($past['error']['code'])->toBe('invalid_data');
});

it('15b. el job envía el día programado una sola vez y no envía antes de tiempo', function () {
    orPropose(OR_OWNER, OwnerTools::PROPOSE_REMINDER, ['plate' => 'ABC123', 'title' => 'Revisar frenos', 'due_date' => orFuture(3)]);
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    $reminder = OwnerReminder::sole();
    $service = app(OwnerReminderService::class);
    $sentBefore = count(ownSent(OR_OWNER));

    // Antes de la hora (en sync el job ya corrió al confirmar y salió por obsoleto).
    expect($service->sendDue($reminder->id, 1))->toBe('stale')
        ->and($reminder->fresh()->sent_at)->toBeNull();

    $this->travelTo($reminder->scheduled_for->addMinutes(5));       // el worker puede retrasarse
    WhatsAppSession::touchInbound(OR_OWNER);

    expect($service->sendDue($reminder->id, 1))->toBe(RegistrantNotifier::SENT_TEXT)
        ->and($service->sendDue($reminder->id, 1))->toBe('stale')        // reintento: no duplica
        ->and(count(ownSent(OR_OWNER)))->toBe($sentBefore + 1)
        ->and(ownBody(ownLastSent(OR_OWNER)))->toContain('Recordatorio de mantenimiento para ABC123: Revisar frenos')
        ->and($reminder->fresh()->status)->toBe(OwnerReminder::SENT)
        ->and($reminder->fresh()->delivery_outcome)->toBe(RegistrantNotifier::SENT_TEXT);
});

it('15c. fuera de la ventana de 24 h sin plantilla aprobada no se envía texto libre y queda «No entregado»', function () {
    $reminder = orDateReminder(2);
    $sentBefore = count(ownSent(OR_OWNER));

    $this->travelTo($reminder->scheduled_for->addMinute());         // la última entrada (al crearlo) ya tiene más de 24 h
    $service = app(OwnerReminderService::class);

    expect($service->sendDue($reminder->id, 1))->toBe(RegistrantNotifier::TEMPLATE_UNAVAILABLE)
        ->and(count(ownSent(OR_OWNER)))->toBe($sentBefore)
        ->and($reminder->fresh()->status)->toBe(OwnerReminder::FAILED)
        ->and($reminder->fresh()->statusLabel())->toBe('No entregado')
        ->and($reminder->fresh()->sent_at)->toBeNull()
        ->and($service->recoverDue())->toBe([]);                    // no se reintenta en bucle
});

it('15d. modificar, desactivar o cancelar deja sin efecto el job anterior', function () {
    $service = app(OwnerReminderService::class);
    orPropose(OR_OWNER, OwnerTools::PROPOSE_REMINDER, ['plate' => 'ABC123', 'title' => 'Aceite', 'due_date' => orFuture(3)]);
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    $reminder = OwnerReminder::sole();

    // Modificar: versión 2 con nueva fecha; el job v1 no envía ni en su hora.
    orPropose(OR_OWNER, OwnerTools::PROPOSE_REMINDER_CHANGE, ['reminder_id' => $reminder->id, 'due_date' => orFuture(6)]);
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    expect($reminder->fresh()->version)->toBe(2)->and($reminder->fresh()->due_date->format('Y-m-d'))->toBe(orFuture(6));

    // Desactivar y reactivar (inmediato, reversible).
    $paused = orPropose(OR_OWNER, OwnerTools::SET_REMINDER_ACTIVE, ['reminder_id' => $reminder->id, 'active' => false]);
    expect($paused['data']['status'])->toBe(OwnerReminder::PAUSED)->and($reminder->fresh()->scheduled_for)->toBeNull();

    $this->travelTo($service->sendTimeFor(orFuture(6))->addMinute());
    WhatsAppSession::touchInbound(OR_OWNER);
    expect($service->sendDue($reminder->id, 1))->toBe('stale')
        ->and($service->sendDue($reminder->id, 2))->toBe('stale')
        ->and($service->sendDue($reminder->id, 3))->toBe('stale');      // desactivado
    $this->travelBack();

    $resumed = orPropose(OR_OWNER, OwnerTools::SET_REMINDER_ACTIVE, ['reminder_id' => $reminder->id, 'active' => true]);
    expect($resumed['data']['status'])->toBe(OwnerReminder::ACTIVE)->and($reminder->fresh()->version)->toBe(4);

    // Cancelar con confirmación: el job vigente (v4) ya no envía.
    orPropose(OR_OWNER, OwnerTools::PROPOSE_REMINDER_CANCELLATION, ['reminder_id' => $reminder->id]);
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    $this->travelTo($service->sendTimeFor(orFuture(6))->addMinute());
    WhatsAppSession::touchInbound(OR_OWNER);

    expect($reminder->fresh()->status)->toBe(OwnerReminder::CANCELLED)
        ->and($service->sendDue($reminder->id, 4))->toBe('stale')
        ->and($service->sendDue($reminder->id, 5))->toBe('stale')
        ->and($reminder->fresh()->sent_at)->toBeNull()
        ->and(OwnerActivityEvent::where('subject_type', 'owner_reminder')->pluck('action')->all())->toBe(['created', 'updated', 'paused', 'resumed', 'cancelled']);
});

it('15e. desvincular suspende sus recordatorios: se conservan, no se envían ni al vencer y no se reactivan solos', function () {
    $service = app(OwnerReminderService::class);
    $byDate = orDateReminder(2);
    orPropose(OR_OWNER, OwnerTools::PROPOSE_REMINDER, ['plate' => 'ABC123', 'title' => 'Correa', 'due_mileage' => 60000]);
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    $byMileage = OwnerReminder::latest('id')->first();

    orPropose(OR_OWNER, OwnerTools::PROPOSE_UNLINK, ['plate' => 'ABC123']);
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));

    expect(ownBody(ownLastSent(OR_OWNER)))->toContain('quedaron desactivados')
        ->and([$byDate->fresh()->status, $byMileage->fresh()->status])->toBe([OwnerReminder::PAUSED, OwnerReminder::PAUSED])
        ->and($byDate->fresh()->scheduled_for)->toBeNull()
        ->and($byDate->fresh()->delivery_outcome)->toBe(OwnerReminderService::OUTCOME_SKIPPED_UNLINKED)
        ->and(OwnerActivityEvent::where('subject_type', 'owner_reminder')->where('action', 'suspended')->count())->toBe(2)
        ->and(OwnerActivityEvent::where('action', 'unlinked')->sole()->details['suspended_reminders'])->toBe(2);

    // Vence mientras está desvinculado: ni el job anterior ni la recuperación lo envían.
    $sentBefore = count(ownSent(OR_OWNER));
    $this->travelTo($service->sendTimeFor(orFuture(2))->addDay());
    WhatsAppSession::touchInbound(OR_OWNER);

    expect($service->sendDue($byDate->id, 1))->toBe('stale')
        ->and($service->recoverDue())->toBe([])
        ->and(count(ownSent(OR_OWNER)))->toBe($sentBefore);

    // Volver a vincular NO lo reactiva; reactivarlo con la fecha vencida se rechaza.
    ownLink($this->owner, 'ABC123');
    expect($byDate->fresh()->status)->toBe(OwnerReminder::PAUSED);

    $resume = orPropose(OR_OWNER, OwnerTools::SET_REMINDER_ACTIVE, ['reminder_id' => $byDate->id, 'active' => true]);
    expect($resume['error']['code'])->toBe('past_due')
        ->and($service->recoverDue())->toBe([]);

    // El kilometraje alcanzado no dispara un recordatorio suspendido.
    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['mileage' => 61000]));
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    expect($byMileage->fresh()->status)->toBe(OwnerReminder::PAUSED);

    // Reactivación explícita: el propietario elige fecha nueva y lo reactiva.
    orPropose(OR_OWNER, OwnerTools::PROPOSE_REMINDER_CHANGE, ['reminder_id' => $byDate->id, 'due_date' => orFuture(5)]);
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    $resumed = orPropose(OR_OWNER, OwnerTools::SET_REMINDER_ACTIVE, ['reminder_id' => $byDate->id, 'active' => true]);

    expect($resumed['data']['status'])->toBe(OwnerReminder::ACTIVE)
        ->and($byDate->fresh()->scheduled_for)->not->toBeNull()
        ->and($byDate->fresh()->delivery_outcome)->toBeNull();
});

it('15e2. defensa en el envío: sin vínculo activo o sin acceso, el envío suspende el recordatorio en vez de dejarlo pendiente', function () {
    $service = app(OwnerReminderService::class);
    $reminder = orDateReminder(2);

    // Vínculo retirado por fuera del servicio (sin suspensión previa).
    \App\Models\OwnerVehicle::where('contact_id', $this->owner->id)->update(['status' => \App\Models\OwnerVehicle::REMOVED]);
    $this->travelTo($reminder->scheduled_for->addMinute());
    WhatsAppSession::touchInbound(OR_OWNER);
    $sentBefore = count(ownSent(OR_OWNER));

    expect($service->sendDue($reminder->id, 1))->toBe(OwnerReminderService::OUTCOME_SKIPPED_UNLINKED)
        ->and($reminder->fresh()->status)->toBe(OwnerReminder::PAUSED)
        ->and($service->recoverDue())->toBe([])
        ->and(count(ownSent(OR_OWNER)))->toBe($sentBefore);

    // Modo subscription sin suscripción verificable.
    $this->travelBack();
    \App\Models\OwnerVehicle::where('contact_id', $this->owner->id)->update(['status' => \App\Models\OwnerVehicle::ACTIVE]);
    $other = orDateReminder(3, 'SOAT');
    config(['owners.access_mode' => 'subscription']);
    $this->travelTo($other->scheduled_for->addMinute());
    $sentBefore = count(ownSent(OR_OWNER));

    expect($service->sendDue($other->id, 1))->toBe(OwnerReminderService::OUTCOME_SKIPPED_ACCESS)
        ->and($other->fresh()->status)->toBe(OwnerReminder::PAUSED)
        ->and($other->fresh()->sent_at)->toBeNull()
        ->and($service->recoverDue())->toBe([])
        ->and(count(ownSent(OR_OWNER)))->toBe($sentBefore);
});

it('15h. Meta rechaza de forma definitiva: «No entregado», un solo intento', function () {
    $reminder = orDateReminder(2);
    $this->travelTo($reminder->scheduled_for->addMinute());
    WhatsAppSession::touchInbound(OR_OWNER);
    orMetaReplies(fn () => Http::response(['error' => ['code' => 131026, 'message' => 'Message undeliverable']], 400));
    $service = app(OwnerReminderService::class);

    expect($service->sendDue($reminder->id, 1))->toBe(OwnerReminderService::OUTCOME_REJECTED)
        ->and($reminder->fresh()->status)->toBe(OwnerReminder::FAILED)
        ->and($reminder->fresh()->delivery_attempts)->toBe(1)
        ->and($service->recoverDue())->toBe([])
        ->and(count(ownSent(OR_OWNER)))->toBe(1);
});

it('15i. rechazo temporal de Meta (sin WAMID): se reintenta con límite y no se duplica', function () {
    $reminder = orDateReminder(2);
    $service = app(OwnerReminderService::class);
    orMetaReplies(fn () => Http::response(['error' => ['code' => 130429, 'message' => 'Rate limit']], 429));

    Queue::fake();
    $this->travelTo($reminder->scheduled_for->addMinute());
    WhatsAppSession::touchInbound(OR_OWNER);
    expect($service->sendDue($reminder->id, 1))->toBe(OwnerReminderService::OUTCOME_RETRY_SCHEDULED);

    $fresh = $reminder->fresh();
    expect($fresh->status)->toBe(OwnerReminder::ACTIVE)
        ->and($fresh->sent_at)->toBeNull()
        ->and($fresh->delivery_attempts)->toBe(1)
        ->and($fresh->scheduled_for->equalTo(now()->addMinutes(OwnerReminderService::RETRY_AFTER_MINUTES)))->toBeTrue()
        ->and($service->recoverDue())->toBe([]);                    // todavía no toca
    Queue::assertPushed(SendOwnerReminder::class, fn ($job) => $job->reminderId === $reminder->id && $job->version === 1);

    $this->travel(OwnerReminderService::RETRY_AFTER_MINUTES + 1)->minutes();
    expect($service->sendDue($reminder->id, 1))->toBe(OwnerReminderService::OUTCOME_RETRY_SCHEDULED);
    $this->travel(OwnerReminderService::RETRY_AFTER_MINUTES + 1)->minutes();
    expect($service->sendDue($reminder->id, 1))->toBe(OwnerReminderService::OUTCOME_RETRIES_EXHAUSTED)
        ->and($reminder->fresh()->status)->toBe(OwnerReminder::FAILED)
        ->and($reminder->fresh()->statusLabel())->toBe('No entregado')
        ->and($reminder->fresh()->delivery_attempts)->toBe(OwnerReminderService::MAX_DELIVERY_ATTEMPTS)
        ->and($service->sendDue($reminder->id, 1))->toBe('stale')
        ->and(count(ownSent(OR_OWNER)))->toBe(OwnerReminderService::MAX_DELIVERY_ATTEMPTS);

});

it('15i2. tras un rechazo temporal, si Meta acepta el reintento queda aceptado una sola vez', function () {
    $service = app(OwnerReminderService::class);
    $replies = [Http::response(['error' => ['code' => 130429, 'message' => 'Rate limit']], 429), Http::response(['messages' => [['id' => 'wamid.ok']]])];
    $second = orDateReminder(3, 'SOAT');
    orMetaReplies(function () use (&$replies) {
        return array_shift($replies);
    });
    $this->travelTo($second->scheduled_for->addMinute());
    WhatsAppSession::touchInbound(OR_OWNER);

    expect($service->sendDue($second->id, 1))->toBe(OwnerReminderService::OUTCOME_RETRY_SCHEDULED);
    $this->travel(OwnerReminderService::RETRY_AFTER_MINUTES + 1)->minutes();
    expect($service->recoverDue())->toBe([$second->id])              // el job de la recuperación lo envía
        ->and($second->fresh()->status)->toBe(OwnerReminder::SENT)
        ->and($second->fresh()->delivery_attempts)->toBe(2)
        ->and($service->recoverDue())->toBe([])
        ->and(count(ownSent(OR_OWNER)))->toBe(2);
});

it('15j. sin respuesta de Meta (timeout o red): «Envío no confirmado» y nunca se repite', function () {
    $reminder = orDateReminder(2);
    $this->travelTo($reminder->scheduled_for->addMinute());
    WhatsAppSession::touchInbound(OR_OWNER);
    orMetaReplies(fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: timed out'));
    $service = app(OwnerReminderService::class);

    expect($service->sendDue($reminder->id, 1))->toBe(OwnerReminderService::OUTCOME_UNCERTAIN)
        ->and($reminder->fresh()->status)->toBe(OwnerReminder::SENT)
        ->and($reminder->fresh()->statusLabel())->toBe('Envío no confirmado')
        ->and($service->sendDue($reminder->id, 1))->toBe('stale')
        ->and($service->recoverDue())->toBe([]);

    $list = orPropose(OR_OWNER, OwnerTools::LIST_REMINDERS, ['include_closed' => true])['data']['reminders'];
    expect($list[0]['status_label'])->toBe('Envío no confirmado')
        ->and($list[0]['schedule'])->toContain('no confirmó si lo recibió');
});

it('15k. job perdido: el worker existente (evento Looping) lo recupera desde la base de datos, una pasada por intervalo', function () {
    // En la cola sync el job original ya corrió al confirmar (adelantado → obsoleto): equivale a un job perdido.
    $first = orDateReminder(2);
    $second = orDateReminder(4, 'SOAT');
    $sentBefore = count(ownSent(OR_OWNER));

    // Sin worker no hay envío aunque venza: solo el job o la recuperación envían.
    $this->travelTo($first->scheduled_for->addMinutes(5));
    WhatsAppSession::touchInbound(OR_OWNER);
    expect($first->fresh()->status)->toBe(OwnerReminder::ACTIVE);

    event(new \Illuminate\Queue\Events\Looping('database', 'default'));

    expect($first->fresh()->status)->toBe(OwnerReminder::SENT)
        ->and($second->fresh()->status)->toBe(OwnerReminder::ACTIVE)    // aún no vence
        ->and(count(ownSent(OR_OWNER)))->toBe($sentBefore + 1);

    $this->travelTo($second->scheduled_for->addMinute());
    WhatsAppSession::touchInbound(OR_OWNER);
    \Illuminate\Support\Facades\Cache::put(OwnerReminderService::RECOVERY_LOCK_KEY, 1, OwnerReminderService::RECOVERY_INTERVAL_SECONDS);
    event(new \Illuminate\Queue\Events\Looping('database', 'default'));
    expect($second->fresh()->status)->toBe(OwnerReminder::ACTIVE)        // dentro del intervalo: no hay otra pasada
        ->and(app(OwnerReminderService::class)->recoverFromWorker())->toBeNull();

    $this->travel(OwnerReminderService::RECOVERY_INTERVAL_SECONDS + 1)->seconds();
    event(new \Illuminate\Queue\Events\Looping('database', 'default'));
    event(new \Illuminate\Queue\Events\Looping('database', 'default'));

    expect($second->fresh()->status)->toBe(OwnerReminder::SENT)
        ->and(count(ownSent(OR_OWNER)))->toBe($sentBefore + 2);
});

it('15l. la recuperación solo despacha jobs (sin llamadas a Meta) y no duplica uno pendiente', function () {
    $reminder = orDateReminder(2);
    $sentBefore = count(Http::recorded());
    Queue::fake();
    $service = app(OwnerReminderService::class);
    $this->travelTo($reminder->scheduled_for->addMinute());

    expect($service->recoverDue())->toBe([$reminder->id])
        ->and($service->recoverDue())->toBe([$reminder->id])
        ->and(count(Http::recorded()))->toBe($sentBefore);            // ninguna llamada a Meta en la pasada
    Queue::assertPushedTimes(SendOwnerReminder::class, 1);            // único mientras espera en la cola

    // Si el job pendiente se pierde, el candado caduca y la siguiente pasada lo vuelve a despachar.
    $this->travel((new SendOwnerReminder($reminder->id, 1))->uniqueFor + 1)->seconds();
    $service->recoverDue();
    Queue::assertPushedTimes(SendOwnerReminder::class, 2);
});

it('15m. antigüedad máxima: un recordatorio muy atrasado no se envía tarde; dentro del margen sí', function () {
    $service = app(OwnerReminderService::class);
    $late = orDateReminder(2);
    $onTime = orDateReminder(3, 'SOAT');
    $sentBefore = count(ownSent(OR_OWNER));
    $max = (int) config('owners.reminder_max_delay_hours');

    // Worker detenido más allá del margen: al volver, se cierra como vencido sin llamar a Meta.
    $this->travelTo($late->scheduled_for->addHours($max)->addMinute());
    WhatsAppSession::touchInbound(OR_OWNER);
    event(new \Illuminate\Queue\Events\Looping('database', 'default'));

    expect($late->fresh()->status)->toBe(OwnerReminder::FAILED)
        ->and($late->fresh()->delivery_outcome)->toBe(OwnerReminderService::OUTCOME_EXPIRED)
        ->and($late->fresh()->statusLabel())->toBe('Vencido sin enviar')
        ->and(count(ownSent(OR_OWNER)))->toBe($sentBefore)
        ->and(OwnerActivityEvent::where('subject_id', $late->id)->where('action', 'expired')->count())->toBe(1);

    // Dentro del margen: se envía aunque llegue tarde.
    $this->travelTo($onTime->scheduled_for->addHours($max - 1));
    WhatsAppSession::touchInbound(OR_OWNER);
    expect($service->sendDue($onTime->id, 1))->toBe(RegistrantNotifier::SENT_TEXT);
});

it('15n. estados reales de WhatsApp: aceptado no es entregado; los webhooks delivered, read y failed se reflejan', function () {
    $service = app(OwnerReminderService::class);
    $ok = orDateReminder(2);
    $this->travelTo($ok->scheduled_for->addMinute());
    WhatsAppSession::touchInbound(OR_OWNER);
    orMetaReplies(fn () => Http::response(['messages' => [['id' => 'wamid.reminder.ok']]]));
    $service->sendDue($ok->id, 1);
    $ok = $ok->fresh();

    expect($ok->status)->toBe(OwnerReminder::SENT)
        ->and($ok->message->wamid)->toBe('wamid.reminder.ok')
        ->and($ok->statusLabel())->toBe('Aceptado por WhatsApp (entrega sin confirmar)');

    config(['services.whatsapp.app_secret' => TEST_META_APP_SECRET]);
    $status = fn (string $wamid, string $state, array $extra = []) => postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [], [['id' => $wamid, 'status' => $state, 'recipient_id' => OR_OWNER, 'timestamp' => (string) now()->getTimestamp()] + $extra])))->assertOk();

    $status('wamid.reminder.ok', 'delivered');
    expect($ok->fresh()->statusLabel())->toBe('Entregado');
    $status('wamid.reminder.ok', 'read');
    expect($ok->fresh()->statusLabel())->toBe('Leído');
    $status('wamid.reminder.ok', 'sent');                            // atrasado: no retrocede
    expect($ok->fresh()->statusLabel())->toBe('Leído');

    // Meta lo aceptó y después informó el fallo: no entregado, y no se reenvía (ya tiene WAMID).
    $this->travelBack();
    $bad = orDateReminder(3, 'SOAT');
    $this->travelTo($bad->scheduled_for->addMinute());
    WhatsAppSession::touchInbound(OR_OWNER);
    orMetaReplies(fn () => Http::response(['messages' => [['id' => 'wamid.reminder.bad']]]));
    $service->sendDue($bad->id, 1);
    $status('wamid.reminder.bad', 'failed', ['errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]);

    $list = orPropose(OR_OWNER, OwnerTools::LIST_REMINDERS, ['include_closed' => true])['data']['reminders'];
    $row = collect($list)->firstWhere('reminder_id', $bad->id);

    expect($bad->fresh()->statusLabel())->toBe('No entregado (WhatsApp informó un fallo)')
        ->and($row['schedule'])->toContain('informó que no pudo entregarlo')
        ->and($service->recoverDue())->toBe([])
        ->and(collect(Http::recorded())->filter(fn ($r) => str_contains(json_encode($r[0]->data()), 'SOAT'))->count())->toBe(1);
});

it('15o. Meta responde 2xx sin WAMID: no se presenta como aceptado y no se repite', function () {
    $reminder = orDateReminder(2);
    $this->travelTo($reminder->scheduled_for->addMinute());
    WhatsAppSession::touchInbound(OR_OWNER);
    orMetaReplies(fn () => Http::response(['messaging_product' => 'whatsapp']));
    $service = app(OwnerReminderService::class);

    expect($service->sendDue($reminder->id, 1))->toBe(RegistrantNotifier::SENT_TEXT)
        ->and($reminder->fresh()->message->wamid)->toBeNull()
        ->and($reminder->fresh()->statusLabel())->toBe('Envío no confirmado')
        ->and($service->recoverDue())->toBe([]);
});

it('15f. recordatorio por kilometraje: se avisa al registrar un kilometraje que lo alcanza', function () {
    orPropose(OR_OWNER, OwnerTools::PROPOSE_REMINDER, ['plate' => 'ABC123', 'title' => 'Cambio de correa', 'due_mileage' => 60000]);
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    $reminder = OwnerReminder::sole();

    expect($reminder->scheduled_for)->toBeNull();

    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['mileage' => 55000]));
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));
    expect($reminder->fresh()->status)->toBe(OwnerReminder::ACTIVE);

    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(['mileage' => 60200, 'description' => 'Rotación de llantas']));
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));

    expect($reminder->fresh()->status)->toBe(OwnerReminder::SENT)
        ->and($reminder->fresh()->delivery_outcome)->toBe(OwnerReminderService::OUTCOME_MILEAGE_IN_CHAT)
        ->and(ownBody(ownLastSent(OR_OWNER)))->toContain("recordatorio #{$reminder->id}: Cambio de correa (60000 km)");
});

it('15g. un recordatorio sin fecha ni kilometraje queda sin programar', function () {
    Queue::fake();
    orPropose(OR_OWNER, OwnerTools::PROPOSE_REMINDER, ['plate' => 'ABC123', 'title' => 'Revisar luces']);
    ownPress(OR_OWNER, ownConfirmButton(OR_OWNER));

    expect(OwnerReminder::sole()->scheduled_for)->toBeNull();
    Queue::assertNotPushed(SendOwnerReminder::class);
});

// ── 16. Reintentos y duplicados ─────────────────────────────────────────

it('16. reintentos: mismo mensaje = una propuesta; doble confirmación = un registro; doble registro = un consentimiento', function () {
    // El mismo WAMID procesado dos veces (reintento) deja una sola propuesta.
    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(), 'wamid.retry-1');
    orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(), 'wamid.retry-1');
    expect(OwnerDraft::where('source_message_id', 'wamid.retry-1')->count())->toBe(1);

    $button = ownConfirmButton(OR_OWNER);
    ownPress(OR_OWNER, $button, 'wamid.press-1');
    ownPress(OR_OWNER, $button, 'wamid.press-2');

    expect(VehicleMaintenanceRecord::count())->toBe(1)
        ->and(ownBody(ownLastSent(OR_OWNER)))->toBe('Eso ya se guardó: no se repitió.')
        ->and(OwnerActivityEvent::where('action', 'created')->where('subject_type', 'maintenance_record')->count())->toBe(1);

    // Tras confirmar, el mismo mensaje reprocesado no crea una propuesta nueva.
    $again = orPropose(OR_OWNER, OwnerTools::PROPOSE_RECORD, orRecordArgs(), 'wamid.retry-1');
    expect($again['data']['status'])->toBe('already_decided')
        ->and(OwnerDraft::count())->toBe(1);

    // Doble pulsación de «Registrarme».
    app(OwnerRegistrationService::class)->offer(OR_OTHER, \App\Services\Conversations\ConversationContext::guest());
    $register = collect(ownButtons(OR_OTHER))->first(fn ($id) => str_starts_with($id, 'owr:yes'));
    ownPress(OR_OTHER, $register, 'wamid.reg-1');
    ownPress(OR_OTHER, $register, 'wamid.reg-2');

    expect(ContactConsent::whereHas('contact', fn ($q) => $q->where('phone', OR_OTHER))->count())->toBe(1)
        ->and(ownBody(ownLastSent(OR_OTHER)))->toContain('Ya estabas registrado');
});
