<?php

namespace App\Services\Owner;

use App\Models\Contact;
use App\Models\OwnerDraft;
use App\Models\OwnerReminder;
use App\Models\VehicleMaintenanceRecord;
use App\Models\WhatsAppMessage;
use App\Services\Conversations\ConversationContext;
use App\Services\WhatsAppService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Propuestas del propietario: vista previa con «Confirmar» / «Cancelar».
 * Nada se guarda sin el botón; al pulsarlo se vuelve a validar todo (dueño,
 * vigencia, vínculo, revisión o versión). Una propuesta confirmada produce
 * una sola operación (bloqueo + estado), aunque el botón llegue dos veces.
 *
 * Botones: own:{ok|no}:{id}:{nonce}.
 */
class OwnerDraftService
{
    public const BUTTON_PREFIX = 'own:';
    public const ACTION_CONFIRM = 'ok';
    public const ACTION_CANCEL = 'no';

    public const NOT_AVAILABLE = 'Esa opción ya no está disponible. Si todavía quieres hacerlo, pídemelo de nuevo.';

    public function __construct(
        private readonly OwnerVehicleService $vehicles,
        private readonly MaintenanceRecordService $records,
        private readonly OwnerReminderService $reminders,
    ) {}

    /**
     * Crea la propuesta (o actualiza la del mismo mensaje y tipo, si la IA
     * la vuelve a llamar en el mismo turno). Las demás propuestas pendientes
     * del mismo tipo quedan sin efecto: vale solo la última vista previa.
     */
    public function propose(Contact $owner, string $kind, array $data, ?string $messageId): OwnerDraft
    {
        return DB::transaction(function () use ($owner, $kind, $data, $messageId) {
            // Serializa las propuestas del mismo propietario: dos procesos con el
            // mismo mensaje no chocan en el índice único y, con mensajes
            // distintos, nunca quedan dos vistas previas vigentes del mismo tipo.
            Contact::whereKey($owner->id)->lockForUpdate()->first();

            $existing = $messageId === null ? null : OwnerDraft::where('contact_id', $owner->id)
                ->where('kind', $kind)
                ->where('source_message_id', $messageId)
                ->lockForUpdate()
                ->first();

            if ($existing && $existing->status !== OwnerDraft::PROPOSED) {
                return $existing;
            }

            OwnerDraft::where('contact_id', $owner->id)
                ->where('kind', $kind)
                ->where('status', OwnerDraft::PROPOSED)
                ->when($existing, fn ($q) => $q->whereKeyNot($existing->id))
                ->update(['status' => OwnerDraft::SUPERSEDED, 'decided_at' => now()]);

            $draft = $existing ?? new OwnerDraft(['contact_id' => $owner->id, 'kind' => $kind, 'source_message_id' => $messageId]);
            $draft->forceFill([
                'status' => OwnerDraft::PROPOSED,
                'data' => $data,
                'nonce' => Str::random(12),
                'expires_at' => now()->addMinutes(max(1, (int) config('owners.draft_ttl_minutes'))),
            ])->save();

            return $draft;
        });
    }

    public static function handles(?string $replyId): bool
    {
        return $replyId !== null && str_starts_with($replyId, self::BUTTON_PREFIX);
    }

    /** @return array{action: string, id: int, nonce: string}|null */
    public static function parseButton(string $replyId): ?array
    {
        return preg_match('/^own:(ok|no):(\d+):([A-Za-z0-9]{12})$/', $replyId, $m)
            ? ['action' => $m[1], 'id' => (int) $m[2], 'nonce' => $m[3]]
            : null;
    }

    /** Envía la vista previa con sus botones y la guarda en el historial del propietario. */
    public function sendPreview(OwnerDraft $draft, string $phone): bool
    {
        $body = $this->previewText($draft) . "\n\nPulsa «Confirmar» para guardarlo o «Cancelar». Si algo no está bien, escríbeme la corrección: te enviaré una vista previa nueva.";
        $message = WhatsAppMessage::create([
            ...ConversationContext::owner()->attributes(),
            'customer_phone' => $phone,
            'role' => 'assistant',
            'content' => $body,
        ]);

        $sent = WhatsAppService::sendButtons($phone, $body, [
            self::BUTTON_PREFIX . self::ACTION_CONFIRM . ":{$draft->id}:{$draft->nonce}" => 'Confirmar',
            self::BUTTON_PREFIX . self::ACTION_CANCEL . ":{$draft->id}:{$draft->nonce}" => 'Cancelar',
        ], $message->id);

        if (!$sent) {
            $message->update(['delivery_status' => 'failed']);
            Log::warning('OWNER_PREVIEW_NOT_DELIVERED', ['draft_id' => $draft->id, 'kind' => $draft->kind]);
        }

        return $sent;
    }

    /**
     * Decide una propuesta con su botón. El dueño ya fue autorizado por quien
     * llama (OwnerAccess); aquí se valida que la propuesta sea suya y vigente.
     *
     * @return string respuesta para el propietario
     */
    public function decide(Contact $owner, array $button, ?string $wamid): string
    {
        return DB::transaction(function () use ($owner, $button, $wamid) {
            $draft = OwnerDraft::where('contact_id', $owner->id)->whereKey($button['id'])->lockForUpdate()->first();

            if (!$draft || !hash_equals($draft->nonce, $button['nonce'])) {
                return self::NOT_AVAILABLE;
            }

            if ($draft->status === OwnerDraft::CONFIRMED) {
                return 'Eso ya se guardó: no se repitió.';
            }

            if ($draft->status === OwnerDraft::CANCELLED && $button['action'] === self::ACTION_CANCEL) {
                return 'Ya estaba cancelado. No se guardó nada.';
            }

            if ($draft->status !== OwnerDraft::PROPOSED) {
                return self::NOT_AVAILABLE;
            }

            if ($draft->expires_at->isPast()) {
                $draft->forceFill(['status' => OwnerDraft::EXPIRED, 'decided_at' => now()])->save();

                return 'Esa vista previa venció y no se guardó nada. Si todavía quieres hacerlo, pídemelo de nuevo.';
            }

            if ($button['action'] === self::ACTION_CANCEL) {
                $draft->forceFill(['status' => OwnerDraft::CANCELLED, 'decided_at' => now(), 'decided_message_id' => $wamid])->save();

                return 'Cancelado. No se guardó nada.';
            }

            try {
                [$resultId, $text] = $this->execute($owner, $draft, $wamid);
            } catch (OwnerException $e) {
                $draft->forceFill(['status' => OwnerDraft::REJECTED, 'decided_at' => now(), 'decided_message_id' => $wamid])->save();

                return $e->getMessage() . ' No se guardó nada.';
            }

            $draft->forceFill(['status' => OwnerDraft::CONFIRMED, 'decided_at' => now(), 'decided_message_id' => $wamid, 'result_id' => $resultId])->save();

            return $text;
        });
    }

    /**
     * @return array{0: ?int, 1: string}
     *
     * @throws OwnerException
     */
    private function execute(Contact $owner, OwnerDraft $draft, ?string $wamid): array
    {
        $d = $draft->data;

        switch ($draft->kind) {
            case OwnerDraft::KIND_LINK_VEHICLE:
                $link = $this->vehicles->link($owner, $d['plate'], $wamid);

                return [$link->id, "✅ Vehículo {$d['plate']} vinculado. Ya puedes consultar su historial (las órdenes de talleres en las que tu número figura como cliente), registrar trabajos o compras y crear recordatorios."];

            case OwnerDraft::KIND_UNLINK_VEHICLE:
                $link = $this->vehicles->unlink($owner, $d['plate'], $wamid);

                return [$link->id, "Listo: el vehículo {$d['plate']} ya no está vinculado a tu número. Sus recordatorios activos quedaron desactivados y se conservan: si lo vuelves a vincular, reactívalos cuando quieras."];

            case OwnerDraft::KIND_CREATE_RECORD:
                $vehicle = $this->vehicles->linkedVehicle($owner, $d['plate']);
                $record = $this->records->create($draft, $owner, $vehicle, $d['record'], $wamid);
                $text = "✅ Registro #{$record->id} guardado para {$vehicle->plate}. Queda como declarado por ti (no verificado por la plataforma).";

                if ($record->mileage !== null) {
                    foreach ($this->reminders->mileageReached($owner, $vehicle, $record->mileage, $wamid) as $reminder) {
                        $text .= "\n🔔 Con ese kilometraje alcanzaste tu recordatorio #{$reminder->id}: {$reminder->title} ({$reminder->due_mileage} km).";
                    }
                }

                return [$record->id, $text];

            case OwnerDraft::KIND_UPDATE_RECORD:
                $this->vehicles->linkedVehicle($owner, $d['plate']);
                $record = $this->records->update($owner, $d['record_id'], $d['revision'], $d['changes'], $wamid);

                return [$record->id, "✅ Registro #{$record->id} corregido. Se conserva el historial del cambio."];

            case OwnerDraft::KIND_DELETE_RECORD:
                $this->vehicles->linkedVehicle($owner, $d['plate']);
                $record = $this->records->delete($owner, $d['record_id'], $d['revision'], $wamid);

                return [$record->id, "Registro #{$record->id} eliminado. Ya no aparece en tu historial; queda constancia de la eliminación."];

            case OwnerDraft::KIND_CREATE_REMINDER:
                $vehicle = $this->vehicles->linkedVehicle($owner, $d['plate']);
                $reminder = $this->reminders->create($draft, $owner, $vehicle, $d['reminder'], $wamid);

                return [$reminder->id, "✅ Recordatorio #{$reminder->id} creado para {$vehicle->plate}: {$reminder->title}. " . $this->scheduleText($reminder)];

            case OwnerDraft::KIND_UPDATE_REMINDER:
                $this->vehicles->linkedVehicle($owner, $d['plate']);
                $reminder = $this->reminders->update($owner, $d['reminder_id'], $d['version'], $d['changes'], $wamid);

                return [$reminder->id, "✅ Recordatorio #{$reminder->id} actualizado: {$reminder->title}. " . $this->scheduleText($reminder)];

            case OwnerDraft::KIND_CANCEL_REMINDER:
                $reminder = $this->reminders->cancel($owner, $d['reminder_id'], $d['version'], $wamid);

                return [$reminder->id, "Recordatorio #{$reminder->id} cancelado. No se enviará."];
        }

        throw new OwnerException('unknown_kind', 'Esa operación no está disponible.');
    }

    public function scheduleText(OwnerReminder $reminder): string
    {
        $parts = [];

        if ($reminder->status === OwnerReminder::PAUSED) {
            return 'Está desactivado: no se enviará hasta que lo reactives.';
        }

        if (in_array($reminder->status, [OwnerReminder::SENT, OwnerReminder::FAILED, OwnerReminder::CANCELLED], true)) {
            return match ($reminder->status === OwnerReminder::SENT ? $reminder->statusLabel() : $reminder->status) {
                OwnerReminder::CANCELLED => 'Está cancelado: no se enviará.',
                OwnerReminder::FAILED => $reminder->delivery_outcome === OwnerReminderService::OUTCOME_EXPIRED
                    ? 'Venció sin enviarse (el aviso se retrasó demasiado). Si quieres, crea uno nuevo.'
                    : 'No se pudo entregar por WhatsApp. Si quieres, crea uno nuevo.',
                'Envío no confirmado' => 'Se intentó enviar, pero WhatsApp no confirmó si lo recibió; no se repite para no duplicarlo.',
                'Avisado en la conversación' => 'Se avisó en esta conversación al registrar el kilometraje.',
                'Entregado', 'Leído' => 'WhatsApp confirmó la entrega.',
                'No entregado (WhatsApp informó un fallo)' => 'WhatsApp aceptó el mensaje, pero luego informó que no pudo entregarlo.',
                default => 'WhatsApp aceptó el mensaje; aún no hay confirmación de entrega.',
            };
        }

        if ($reminder->due_date) {
            $parts[] = 'te escribiré el ' . $reminder->due_date->format('d/m/Y') . ' por la mañana';
        }

        if ($reminder->due_mileage) {
            $parts[] = "te avisaré cuando registres {$reminder->due_mileage} km o más";
        }

        return $parts === []
            ? 'No tiene fecha ni kilometraje: queda guardado sin programar.'
            : ucfirst(implode(' y ', $parts)) . '.';
    }

    public function previewText(OwnerDraft $draft): string
    {
        $d = $draft->data;

        return match ($draft->kind) {
            OwnerDraft::KIND_LINK_VEHICLE => "🚗 Vincular el vehículo {$d['plate']} a tu número.\n"
                . 'Podrás consultar las órdenes de talleres de este vehículo en las que tu número figura como cliente, y registrar tus propios trabajos, compras y recordatorios. No da acceso a trabajos de otros clientes.',
            OwnerDraft::KIND_UNLINK_VEHICLE => "Quitar el vehículo {$d['plate']} de tu número. Tus registros se conservan, pero dejarás de verlo y sus recordatorios no se enviarán.",
            OwnerDraft::KIND_CREATE_RECORD => "📝 Nuevo registro de {$d['plate']} (declarado por ti, no verificado)\n" . $this->recordLines($d['record']),
            OwnerDraft::KIND_UPDATE_RECORD => "✏️ Corregir el registro #{$d['record_id']} de {$d['plate']}\nAsí quedaría:\n" . $this->recordLines([...$d['before'], ...$d['changes']]),
            OwnerDraft::KIND_DELETE_RECORD => "🗑️ Eliminar el registro #{$d['record_id']} de {$d['plate']}:\n" . $this->recordLines($d['before']),
            OwnerDraft::KIND_CREATE_REMINDER => "🔔 Nuevo recordatorio para {$d['plate']}\n" . $this->reminderLines($d['reminder']),
            OwnerDraft::KIND_UPDATE_REMINDER => "✏️ Cambiar el recordatorio #{$d['reminder_id']} de {$d['plate']}\nAsí quedaría:\n" . $this->reminderLines([...$d['before'], ...$d['changes']]),
            OwnerDraft::KIND_CANCEL_REMINDER => "Cancelar el recordatorio #{$d['reminder_id']} de {$d['plate']}: {$d['title']}. No se enviará.",
            default => 'Operación del propietario.',
        };
    }

    private function recordLines(array $r): string
    {
        $date = filled($r['event_date'] ?? null) ? CarbonImmutable::parse($r['event_date'])->format('d/m/Y') : '—';

        return implode("\n", array_filter([
            'Tipo: ' . (VehicleMaintenanceRecord::TYPES[$r['event_type'] ?? ''] ?? '—'),
            "Fecha: {$date}",
            'Detalle: ' . ($r['description'] ?? '—'),
            filled($r['provider'] ?? null) ? "Taller o establecimiento: {$r['provider']}" : null,
            ($r['mileage'] ?? null) !== null ? 'Kilometraje: ' . number_format((int) $r['mileage'], 0, ',', '.') . ' km' : null,
            ($r['amount'] ?? null) !== null ? 'Valor pagado: $' . number_format((float) $r['amount'], 0, ',', '.') : null,
            filled($r['notes'] ?? null) ? "Observaciones: {$r['notes']}" : null,
        ]));
    }

    private function reminderLines(array $r): string
    {
        return implode("\n", [
            'Qué: ' . ($r['title'] ?? '—'),
            'Fecha: ' . (filled($r['due_date'] ?? null) ? CarbonImmutable::parse($r['due_date'])->format('d/m/Y') : 'sin fecha'),
            'Kilometraje: ' . (($r['due_mileage'] ?? null) !== null ? number_format((int) $r['due_mileage'], 0, ',', '.') . ' km' : 'sin kilometraje'),
        ]);
    }
}
