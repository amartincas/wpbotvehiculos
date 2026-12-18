<?php

namespace App\Services\Owner;

use App\Jobs\SendOwnerReminder;
use App\Models\Contact;
use App\Models\OwnerActivityEvent;
use App\Models\OwnerDraft;
use App\Models\OwnerReminder;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use App\Models\WhatsAppTemplate;
use App\Services\Conversations\ConversationContext;
use App\Services\Registration\RegistrantNotifier;
use App\Services\WhatsAppService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Recordatorios de mantenimiento del propietario.
 *
 * - Por FECHA: la fuente de verdad es la fila (status active + scheduled_for).
 *   Se programa un job diferido (cola actual, available_at) como disparador
 *   puntual y, además, el worker existente recupera en cada ciclo los
 *   vencidos sin enviar (recoverFromWorker), por si el job se perdió o falló.
 *   Cada cambio sube la versión: un job de otra versión, adelantado o de un
 *   recordatorio pausado/cancelado no envía nada. El envío se reclama ANTES
 *   de llamar a Meta y el resultado final refleja lo que respondió Meta:
 *   entregado (sent), rechazado o sin plantilla (failed), rechazo temporal
 *   (vuelve a active con reintento acotado) o incierto (sent «no
 *   confirmado»: nunca se repite, para no duplicar el mensaje).
 * - Desvincular el vehículo o perder el acceso SUSPENDE (paused) sus
 *   recordatorios: no se envían ni se reactivan solos.
 * - Por KILOMETRAJE: se avisa cuando el propietario registra un kilometraje
 *   que lo alcanza (no hay lectura automática del odómetro).
 * - Sin fecha ni kilometraje queda sin programar (no se inventan intervalos).
 */
class OwnerReminderService
{
    public const SUBJECT = 'owner_reminder';

    public const OUTCOME_SKIPPED_ACCESS = 'skipped_access';
    public const OUTCOME_SKIPPED_UNLINKED = 'skipped_unlinked';
    public const OUTCOME_SENDING = 'sending';
    public const OUTCOME_UNCERTAIN = 'uncertain';
    public const OUTCOME_REJECTED = 'rejected';
    public const OUTCOME_RETRY_SCHEDULED = 'retry_scheduled';
    public const OUTCOME_RETRIES_EXHAUSTED = 'retries_exhausted';
    public const OUTCOME_EXPIRED = 'expired_unsent';
    public const OUTCOME_MILEAGE_IN_CHAT = 'mileage_reached_in_chat';

    /** Intentos como máximo cuando Meta rechaza de forma temporal (no emitió WAMID: repetir no duplica). */
    public const MAX_DELIVERY_ATTEMPTS = 3;
    public const RETRY_AFTER_MINUTES = 15;

    /** Recuperación desde el worker: como mucho una pasada por intervalo y un lote acotado. */
    public const RECOVERY_INTERVAL_SECONDS = 60;
    public const RECOVERY_BATCH = 20;
    public const RECOVERY_LOCK_KEY = 'owner-reminders:recovery';

    /** Texto sugerido para la plantilla utility de Meta (trámite manual). */
    public const SUGGESTED_TEMPLATE = 'Recordatorio de mantenimiento para tu vehículo {{1}}: {{2}} ({{3}}). Responde a este mensaje si quieres consultarlo o cambiarlo.';

    public function __construct(
        private readonly OwnerAccess $access,
        private readonly OwnerVehicleService $vehicles,
        private readonly RegistrantNotifier $notifier,
    ) {}

    /** @throws OwnerException */
    public function validate(array $input, bool $partial = false): array
    {
        $data = [];
        $errors = [];

        if (array_key_exists('title', $input) || !$partial) {
            $title = trim((string) ($input['title'] ?? ''));

            if ($title === '') {
                throw new OwnerException('missing_fields', 'Falta: qué quieres que te recuerde.', ['title']);
            }

            mb_strlen($title) > 150 ? $errors[] = 'El recordatorio admite hasta 150 caracteres.' : $data['title'] = $title;
        }

        if (array_key_exists('due_date', $input)) {
            $value = is_string($input['due_date']) ? trim($input['due_date']) : null;

            if (blank($value)) {
                $data['due_date'] = null;
            } else {
                $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? CarbonImmutable::createFromFormat('!Y-m-d', $value, config('owners.timezone')) : false;

                if (!$date || $date->format('Y-m-d') !== $value) {
                    $errors[] = 'La fecha debe tener el formato YYYY-MM-DD.';
                } elseif ($date->lt(CarbonImmutable::now(config('owners.timezone'))->startOfDay())) {
                    $errors[] = 'La fecha del recordatorio no puede estar en el pasado.';
                } else {
                    $data['due_date'] = $value;
                }
            }
        }

        if (array_key_exists('due_mileage', $input)) {
            if ($input['due_mileage'] === null || $input['due_mileage'] === '') {
                $data['due_mileage'] = null;
            } else {
                $mileage = filter_var($input['due_mileage'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3_000_000]]);
                $mileage === false ? $errors[] = 'El kilometraje debe ser un número entero válido.' : $data['due_mileage'] = $mileage;
            }
        }

        if ($errors !== []) {
            throw new OwnerException('invalid_data', implode(' ', $errors), $errors);
        }

        return $data;
    }

    /** @throws OwnerException */
    public function own(Contact $owner, mixed $reminderId, bool $locking = false): OwnerReminder
    {
        $id = filter_var($reminderId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $reminder = $id === false ? null : OwnerReminder::where('contact_id', $owner->id)
            ->whereKey($id)
            ->with('vehicle')
            ->when($locking, fn ($q) => $q->lockForUpdate())
            ->first();

        return $reminder ?? throw new OwnerException('not_found', 'No encontré ese recordatorio entre los tuyos.');
    }

    /** Recordatorios del propietario de sus vehículos vinculados (opcionalmente uno). */
    public function listFor(Contact $owner, ?Vehicle $vehicle = null, bool $includeClosed = false): Collection
    {
        return OwnerReminder::where('contact_id', $owner->id)
            ->whereIn('vehicle_id', $vehicle ? [$vehicle->id] : $this->vehicles->linkedVehicles($owner)->pluck('id'))
            ->when(!$includeClosed, fn ($q) => $q->whereIn('status', [OwnerReminder::ACTIVE, OwnerReminder::PAUSED]))
            ->with('vehicle')
            ->orderByRaw('due_date IS NULL')
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();
    }

    public function create(OwnerDraft $draft, Contact $owner, Vehicle $vehicle, array $data, ?string $reference): OwnerReminder
    {
        $basedOn = isset($data['based_on_record_id'])
            ? VehicleMaintenanceRecord::active()->where('contact_id', $owner->id)->where('vehicle_id', $vehicle->id)->whereKey($data['based_on_record_id'])->value('id')
            : null;

        $reminder = OwnerReminder::create([
            'contact_id' => $owner->id,
            'vehicle_id' => $vehicle->id,
            'owner_draft_id' => $draft->id,
            'based_on_record_id' => $basedOn,
            'title' => $data['title'],
            'due_date' => $data['due_date'] ?? null,
            'due_mileage' => $data['due_mileage'] ?? null,
            'status' => OwnerReminder::ACTIVE,
            'version' => 1,
        ]);

        $this->schedule($reminder);
        OwnerActivityEvent::record($owner->id, self::SUBJECT, $reminder->id, 'created', ['after' => $this->snapshot($reminder)], $reference);

        return $reminder;
    }

    /** @throws OwnerException */
    public function update(Contact $owner, int $reminderId, int $version, array $changes, ?string $reference): OwnerReminder
    {
        return DB::transaction(function () use ($owner, $reminderId, $version, $changes, $reference) {
            $reminder = $this->editable($owner, $reminderId, $version);
            $before = $this->snapshot($reminder);

            $reminder->forceFill([...$changes, 'version' => $reminder->version + 1])->save();
            $this->schedule($reminder);
            OwnerActivityEvent::record($owner->id, self::SUBJECT, $reminder->id, 'updated', ['before' => $before, 'after' => $this->snapshot($reminder)], $reference);

            return $reminder;
        });
    }

    /** @throws OwnerException */
    public function cancel(Contact $owner, int $reminderId, int $version, ?string $reference): OwnerReminder
    {
        return DB::transaction(function () use ($owner, $reminderId, $version, $reference) {
            $reminder = $this->editable($owner, $reminderId, $version);

            $reminder->forceFill(['status' => OwnerReminder::CANCELLED, 'scheduled_for' => null, 'version' => $reminder->version + 1])->save();
            OwnerActivityEvent::record($owner->id, self::SUBJECT, $reminder->id, 'cancelled', ['before' => ['status' => OwnerReminder::ACTIVE]], $reference);

            return $reminder;
        });
    }

    /** Desactivar: deja de enviarse hasta reactivarlo (reversible). @throws OwnerException */
    public function pause(Contact $owner, mixed $reminderId, ?string $reference): OwnerReminder
    {
        return DB::transaction(function () use ($owner, $reminderId, $reference) {
            $reminder = $this->own($owner, $reminderId, locking: true);

            if ($reminder->status === OwnerReminder::PAUSED) {
                return $reminder;
            }

            if ($reminder->status !== OwnerReminder::ACTIVE) {
                throw new OwnerException('closed', "El recordatorio #{$reminder->id} está " . mb_strtolower(OwnerReminder::STATUS_LABELS[$reminder->status]) . ': no se puede desactivar.');
            }

            $reminder->forceFill(['status' => OwnerReminder::PAUSED, 'scheduled_for' => null, 'version' => $reminder->version + 1])->save();
            OwnerActivityEvent::record($owner->id, self::SUBJECT, $reminder->id, 'paused', null, $reference);

            return $reminder;
        });
    }

    /** Reactivar un recordatorio desactivado. @throws OwnerException */
    public function resume(Contact $owner, mixed $reminderId, ?string $reference): OwnerReminder
    {
        return DB::transaction(function () use ($owner, $reminderId, $reference) {
            $reminder = $this->own($owner, $reminderId, locking: true);

            if ($reminder->status === OwnerReminder::ACTIVE) {
                return $reminder;
            }

            if ($reminder->status !== OwnerReminder::PAUSED) {
                throw new OwnerException('closed', "El recordatorio #{$reminder->id} está " . mb_strtolower(OwnerReminder::STATUS_LABELS[$reminder->status]) . ': no se puede reactivar.');
            }

            $this->vehicles->linkedVehicle($owner, $reminder->vehicle->plate);

            if ($reminder->due_date && $reminder->due_date->format('Y-m-d') < CarbonImmutable::now(config('owners.timezone'))->format('Y-m-d')) {
                throw new OwnerException('past_due', "La fecha del recordatorio #{$reminder->id} ({$reminder->due_date->format('Y-m-d')}) ya pasó: cámbiala para reactivarlo.");
            }

            $reminder->forceFill(['status' => OwnerReminder::ACTIVE, 'delivery_outcome' => null, 'version' => $reminder->version + 1])->save();
            $this->schedule($reminder);
            OwnerActivityEvent::record($owner->id, self::SUBJECT, $reminder->id, 'resumed', null, $reference);

            return $reminder;
        });
    }

    /**
     * El propietario registró un kilometraje: los recordatorios activos de ese
     * vehículo que lo alcanzan se dan por enviados en la propia conversación.
     *
     * @return Collection<int, OwnerReminder>
     */
    public function mileageReached(Contact $owner, Vehicle $vehicle, int $mileage, ?string $reference): Collection
    {
        return DB::transaction(function () use ($owner, $vehicle, $mileage, $reference) {
            $ids = OwnerReminder::where('contact_id', $owner->id)
                ->where('vehicle_id', $vehicle->id)
                ->where('status', OwnerReminder::ACTIVE)
                ->whereNotNull('due_mileage')
                ->where('due_mileage', '<=', $mileage)
                ->pluck('id');

            // Bloqueo por clave primaria y estado revalidado (ver suspendForVehicle).
            $due = OwnerReminder::whereKey($ids)->orderBy('id')->lockForUpdate()->get()
                ->where('status', OwnerReminder::ACTIVE)
                ->values();

            foreach ($due as $reminder) {
                $reminder->forceFill([
                    'status' => OwnerReminder::SENT,
                    'sent_at' => now(),
                    'scheduled_for' => null,
                    'delivery_outcome' => self::OUTCOME_MILEAGE_IN_CHAT,
                    'version' => $reminder->version + 1,
                ])->save();
                OwnerActivityEvent::record($owner->id, self::SUBJECT, $reminder->id, 'mileage_reached', ['mileage' => $mileage], $reference);
            }

            return $due;
        });
    }

    /**
     * Envío de un recordatorio vencido (desde el job diferido o desde la
     * recuperación del worker). Vuelve a validar todo bajo bloqueo de la fila
     * y reclama el envío antes de llamar a Meta. Devuelve el resultado.
     */
    public function sendDue(int $reminderId, int $version): string
    {
        $claimed = DB::transaction(function () use ($reminderId, $version) {
            $reminder = OwnerReminder::with(['vehicle', 'contact'])->lockForUpdate()->find($reminderId);

            if (!$reminder
                || $reminder->status !== OwnerReminder::ACTIVE
                || $reminder->version !== $version
                || $reminder->sent_at !== null
                || $reminder->scheduled_for === null
                || $reminder->scheduled_for->isFuture()) {
                return 'stale';
            }

            // Antigüedad máxima respecto al momento programado: un aviso muy
            // atrasado (worker detenido) no se envía tarde. Los reintentos
            // acotados solo amplían el margen RETRY_AFTER_MINUTES cada uno.
            if (now()->greaterThan($reminder->scheduled_for->copy()->addHours(max(1, (int) config('owners.reminder_max_delay_hours'))))) {
                $reminder->forceFill(['status' => OwnerReminder::FAILED, 'scheduled_for' => null, 'delivery_outcome' => self::OUTCOME_EXPIRED])->save();
                OwnerActivityEvent::record($reminder->contact_id, self::SUBJECT, $reminder->id, 'expired', ['due_date' => $reminder->due_date?->format('Y-m-d')], null);

                return self::OUTCOME_EXPIRED;
            }

            try {
                $owner = $this->access->authorize($reminder->contact_id);
            } catch (OwnerException) {
                return $this->suspend($reminder, self::OUTCOME_SKIPPED_ACCESS, null);
            }

            if (!$this->vehicles->isLinked($owner, $reminder->vehicle->plate)) {
                return $this->suspend($reminder, self::OUTCOME_SKIPPED_UNLINKED, null);
            }

            $reminder->forceFill([
                'status' => OwnerReminder::SENT,
                'sent_at' => now(),
                'delivery_outcome' => self::OUTCOME_SENDING,
                'delivery_attempts' => $reminder->delivery_attempts + 1,
            ])->save();

            return $reminder;
        }, attempts: 3); // un interbloqueo de InnoDB se reintenta: todo se revalida bajo bloqueo

        if (!$claimed instanceof OwnerReminder) {
            if ($claimed !== 'stale') {
                Log::info('OWNER_REMINDER_SKIPPED', ['reminder_id' => $reminderId, 'outcome' => $claimed]);
            }

            return $claimed;
        }

        $due = $claimed->due_date?->format('d/m/Y') ?? '';
        $outcome = $this->notifier->deliverToContact(
            $claimed->contact,
            ConversationContext::owner(),
            "🔔 Recordatorio de mantenimiento para {$claimed->vehicle->plate}: {$claimed->title}" . ($due !== '' ? " (programado para el {$due})" : '') . '. Escríbeme si quieres consultarlo o cambiarlo.',
            WhatsAppTemplate::PURPOSE_MAINTENANCE_REMINDER,
            ['plate' => $claimed->vehicle->plate, 'title' => $claimed->title, 'due_date' => $due],
        );

        $claimed->forceFill(['whatsapp_message_id' => $this->notifier->lastMessageId])->save();
        $outcome = $this->settle($claimed, $outcome, $this->notifier->lastFailure['kind'] ?? null);
        Log::info('OWNER_REMINDER_DELIVERY', ['reminder_id' => $claimed->id, 'outcome' => $outcome, 'attempt' => $claimed->delivery_attempts]);

        return $outcome;
    }

    /**
     * Recupera los recordatorios por fecha vencidos y sin enviar leyendo la
     * base de datos (no depende de que el job original siga en la cola).
     * Solo DESPACHA jobs: ninguna llamada a Meta ocurre aquí, así el worker
     * no queda bloqueado. SendOwnerReminder es único por recordatorio y
     * versión hasta que empieza a procesarse: un job ya pendiente no se
     * duplica, y si coinciden dos, el bloqueo de la fila en sendDue deja
     * enviar a uno solo.
     *
     * @return list<int> ids de los recordatorios despachados
     */
    public function recoverDue(int $limit = self::RECOVERY_BATCH): array
    {
        $due = OwnerReminder::where('status', OwnerReminder::ACTIVE)
            ->whereNull('sent_at')
            ->whereNotNull('scheduled_for')
            ->where('scheduled_for', '<=', now())
            ->orderBy('scheduled_for')
            ->limit($limit)
            ->get(['id', 'version']);

        foreach ($due as $reminder) {
            SendOwnerReminder::dispatch($reminder->id, $reminder->version);
        }

        return $due->pluck('id')->all();
    }

    /**
     * Gancho del worker existente (evento Looping de queue:work, que el
     * runner del servidor ejecuta en cada ciclo): una pasada de recuperación
     * por intervalo (Cache::add es atómico también entre procesos con la
     * caché de base de datos). Nunca interrumpe al worker.
     *
     * @return list<int>|null ids despachados; null si otra pasada ocupa el intervalo o falló
     */
    public function recoverFromWorker(): ?array
    {
        try {
            if (!Cache::add(self::RECOVERY_LOCK_KEY, now()->getTimestamp(), self::RECOVERY_INTERVAL_SECONDS)) {
                return null;
            }

            $dispatched = $this->recoverDue();

            if ($dispatched !== []) {
                Log::info('OWNER_REMINDER_RECOVERY', ['dispatched' => count($dispatched)]);
            }

            return $dispatched;
        } catch (\Throwable $e) {
            Log::warning('OWNER_REMINDER_RECOVERY_FAILED', ['error' => class_basename($e)]);

            return null;
        }
    }

    /**
     * Suspende (desactiva) los recordatorios activos de un vehículo que el
     * propietario desvincula. Se conservan; no se reactivan solos al volver a
     * vincularlo. Debe llamarse dentro de la transacción de la desvinculación.
     */
    public function suspendForVehicle(Contact $owner, Vehicle $vehicle, ?string $reference): int
    {
        $ids = OwnerReminder::where('contact_id', $owner->id)
            ->where('vehicle_id', $vehicle->id)
            ->where('status', OwnerReminder::ACTIVE)
            ->pluck('id');

        // Bloqueo por clave primaria (sin bloqueos de hueco en índices
        // secundarios) y estado revalidado: un envío en curso que reclama la
        // fila no forma un interbloqueo; si ya se envió, no se suspende.
        $active = OwnerReminder::whereKey($ids)->orderBy('id')->lockForUpdate()->get()
            ->where('status', OwnerReminder::ACTIVE);

        foreach ($active as $reminder) {
            $this->suspend($reminder, self::OUTCOME_SKIPPED_UNLINKED, $reference);
        }

        return $active->count();
    }

    /** Desactiva un recordatorio activo por una causa del sistema (fila ya bloqueada). */
    private function suspend(OwnerReminder $reminder, string $reason, ?string $reference): string
    {
        $reminder->forceFill([
            'status' => OwnerReminder::PAUSED,
            'scheduled_for' => null,
            'delivery_outcome' => $reason,
            'version' => $reminder->version + 1,
        ])->save();
        OwnerActivityEvent::record($reminder->contact_id, self::SUBJECT, $reminder->id, 'suspended', ['reason' => $reason], $reference);

        return $reason;
    }

    /**
     * Estado final tras llamar a Meta. Solo este proceso tiene el envío
     * reclamado (status sent): nadie más modifica la fila mientras tanto.
     */
    private function settle(OwnerReminder $reminder, string $outcome, ?string $failureKind): string
    {
        if (RegistrantNotifier::wasSent($outcome)) {
            $reminder->forceFill(['delivery_outcome' => $outcome])->save();

            return $outcome;
        }

        if ($outcome === RegistrantNotifier::TEMPLATE_UNAVAILABLE) {
            $reminder->forceFill(['status' => OwnerReminder::FAILED, 'sent_at' => null, 'delivery_outcome' => $outcome])->save();

            return $outcome;
        }

        if ($failureKind === WhatsAppService::FAILURE_RETRYABLE) {
            if ($reminder->delivery_attempts >= self::MAX_DELIVERY_ATTEMPTS) {
                $reminder->forceFill(['status' => OwnerReminder::FAILED, 'sent_at' => null, 'delivery_outcome' => self::OUTCOME_RETRIES_EXHAUSTED])->save();

                return self::OUTCOME_RETRIES_EXHAUSTED;
            }

            // Meta no lo aceptó (sin WAMID): se libera y se reintenta más tarde con la misma versión.
            $at = now()->addMinutes(self::RETRY_AFTER_MINUTES)->toImmutable();
            $reminder->forceFill(['status' => OwnerReminder::ACTIVE, 'sent_at' => null, 'scheduled_for' => $at, 'delivery_outcome' => self::OUTCOME_RETRY_SCHEDULED])->save();
            SendOwnerReminder::dispatch($reminder->id, $reminder->version)->delay($at);

            return self::OUTCOME_RETRY_SCHEDULED;
        }

        if ($failureKind === WhatsAppService::FAILURE_PERMANENT) {
            $reminder->forceFill(['status' => OwnerReminder::FAILED, 'sent_at' => null, 'delivery_outcome' => self::OUTCOME_REJECTED])->save();

            return self::OUTCOME_REJECTED;
        }

        // Sin respuesta de Meta (timeout, red, 5xx sin error): pudo aceptarlo. Queda «no confirmado» y no se repite.
        $reminder->forceFill(['delivery_outcome' => self::OUTCOME_UNCERTAIN])->save();

        return self::OUTCOME_UNCERTAIN;
    }

    public function snapshot(OwnerReminder $reminder): array
    {
        return [
            'plate' => $reminder->vehicle?->plate,
            'title' => $reminder->title,
            'due_date' => $reminder->due_date?->format('Y-m-d'),
            'due_mileage' => $reminder->due_mileage,
            'status' => $reminder->status,
            'version' => $reminder->version,
        ];
    }

    /** Momento de envío de una fecha: la hora configurada del día, en la zona del propietario. */
    public function sendTimeFor(string $date): CarbonImmutable
    {
        $local = CarbonImmutable::createFromFormat('!Y-m-d', $date, config('owners.timezone'))
            ->setTime(max(0, min(23, (int) config('owners.reminder_hour'))), 0);

        return $local->setTimezone(config('app.timezone'));
    }

    /** Programa (o reprograma) el envío por fecha. Un job anterior queda obsoleto por la versión. */
    private function schedule(OwnerReminder $reminder): void
    {
        if ($reminder->status !== OwnerReminder::ACTIVE || $reminder->due_date === null) {
            $reminder->forceFill(['scheduled_for' => null])->save();

            return;
        }

        $at = $this->sendTimeFor($reminder->due_date->format('Y-m-d'));
        $at = $at->isPast() ? now()->toImmutable() : $at;
        $reminder->forceFill(['scheduled_for' => $at])->save();

        SendOwnerReminder::dispatch($reminder->id, $reminder->version)->delay($at)->afterCommit();
    }

    /** @throws OwnerException */
    private function editable(Contact $owner, int $reminderId, int $version): OwnerReminder
    {
        $reminder = $this->own($owner, $reminderId, locking: true);

        if (!in_array($reminder->status, [OwnerReminder::ACTIVE, OwnerReminder::PAUSED], true)) {
            throw new OwnerException('closed', "El recordatorio #{$reminder->id} está " . mb_strtolower(OwnerReminder::STATUS_LABELS[$reminder->status]) . ': no se puede cambiar.');
        }

        if ($reminder->version !== $version) {
            throw new OwnerException('stale', "El recordatorio #{$reminder->id} cambió después de esta vista previa. No se aplicó nada: pide de nuevo el cambio.");
        }

        return $reminder;
    }
}
