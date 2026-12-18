<?php

namespace App\Services\AI\Tools;

use App\Models\Contact;
use App\Models\OwnerDraft;
use App\Models\OwnerReminder;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use App\Services\Owner\MaintenanceRecordService;
use App\Services\Owner\OwnerAccess;
use App\Services\Owner\OwnerDraftService;
use App\Services\Owner\OwnerException;
use App\Services\Owner\OwnerReminderService;
use App\Services\Owner\OwnerVehicleService;
use App\Services\Workshop\OwnerHistoryService;

/**
 * Tools del PROPIETARIO registrado (contexto owner). El contacto lo fija el
 * sistema; la IA solo interpreta y propone.
 *
 * - Autorización centralizada: cada llamada pasa por OwnerAccess (registro y
 *   modo de acceso) con el contacto recién leído; el acceso a cada vehículo
 *   lo decide OwnerVehicleService (vínculo confirmado).
 * - Escrituras: solo propuestas con vista previa y botones (OwnerDraftService);
 *   nada se guarda sin «Confirmar». La vista previa ES la respuesta del turno
 *   (DeliversOwnReply): el texto de la IA no se envía.
 * - Nunca tocan órdenes de talleres: solo las leen (las visibles para él).
 */
class OwnerTools implements AgentTools, DeliversOwnReply
{
    public const LIST_MY_VEHICLES = 'list_my_vehicles';
    public const GET_MY_HISTORY = 'get_my_vehicle_history';
    public const PROPOSE_LINK = 'propose_vehicle_link';
    public const PROPOSE_UNLINK = 'propose_vehicle_unlink';
    public const PROPOSE_RECORD = 'propose_maintenance_record';
    public const PROPOSE_RECORD_CORRECTION = 'propose_record_correction';
    public const PROPOSE_RECORD_DELETION = 'propose_record_deletion';
    public const LIST_REMINDERS = 'list_my_reminders';
    public const PROPOSE_REMINDER = 'propose_reminder';
    public const PROPOSE_REMINDER_CHANGE = 'propose_reminder_change';
    public const PROPOSE_REMINDER_CANCELLATION = 'propose_reminder_cancellation';
    public const SET_REMINDER_ACTIVE = 'set_reminder_active';

    public const PREVIEW_FAILED_NOTICE = '⚠️ No pude enviarte la vista previa con los botones, así que no se guardó nada. Escríbeme de nuevo en unos minutos.';

    /** Propuestas creadas en esta respuesta: su vista previa se envía al terminar. */
    private array $previewIds = [];

    private bool $ownReply = false;

    public function __construct(
        private readonly Contact $owner,
        private readonly ?string $messageId,
        private readonly OwnerAccess $access,
        private readonly OwnerHistoryService $history,
        private readonly OwnerVehicleService $vehicles,
        private readonly MaintenanceRecordService $records,
        private readonly OwnerReminderService $reminders,
        private readonly OwnerDraftService $drafts,
    ) {}

    public function definitions(): array
    {
        $plate = ['type' => 'string', 'description' => 'Placa del vehículo vinculado.'];
        $recordFields = [
            'event_type' => ['type' => 'string', 'enum' => array_keys(VehicleMaintenanceRecord::TYPES), 'description' => 'maintenance (mantenimiento), repair (reparación), component_replacement (cambio de un componente: pastillas, llantas, batería instalada…), part_purchase (compra de un repuesto), inspection (revisión), other.'],
            'event_date' => ['type' => 'string', 'description' => 'Fecha YYYY-MM-DD en que se hizo o compró. Calcúlala solo si el propietario la dijo («ayer», «el lunes»); si no la dijo, pregúntala.'],
            'description' => ['type' => 'string', 'description' => 'Qué se hizo o qué se compró, con las palabras del propietario.'],
            'provider' => ['type' => 'string', 'description' => 'Taller, proveedor o establecimiento, solo si lo dijo. «Yo mismo» = propietario.'],
            'mileage' => ['type' => 'integer', 'description' => 'Kilometraje, solo si lo dijo.'],
            'amount' => ['type' => 'number', 'description' => 'Valor pagado en pesos, sin separadores, solo si lo dijo.'],
            'notes' => ['type' => 'string', 'description' => 'Observaciones, solo si las dio.'],
        ];

        return [
            ToolResult::fn(self::LIST_MY_VEHICLES, 'Vehículos que el propietario vinculó y confirmó, y placas sugeridas (de órdenes en las que su número figura como cliente) que aún no vinculó.', [
                'type' => 'object', 'properties' => new \stdClass(),
            ]),
            ToolResult::fn(self::GET_MY_HISTORY, 'Historial unificado de sus vehículos vinculados: órdenes de talleres en las que su número fue el cliente (source workshop) y registros declarados por él (source owner_reported, no verificados). Más recientes primero, con totales sobre todas las coincidencias.', [
                'type' => 'object',
                'properties' => [
                    'plate' => ['type' => 'string', 'description' => 'Placa, si pregunta por un vehículo concreto.'],
                    'source' => ['type' => 'string', 'enum' => [OwnerHistoryService::SOURCE_WORKSHOP, OwnerHistoryService::SOURCE_OWNER], 'description' => 'Solo órdenes de talleres o solo sus propios registros.'],
                    'date_from' => ['type' => 'string', 'description' => 'YYYY-MM-DD inclusivo.'],
                    'date_to' => ['type' => 'string', 'description' => 'YYYY-MM-DD inclusivo.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => OwnerHistoryService::MAX_LIMIT],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Paginación: usa next_offset.'],
                ],
            ]),
            ToolResult::fn(self::PROPOSE_LINK, 'Propone VINCULAR un vehículo a su número. NO lo vincula: el sistema envía la vista previa con «Confirmar» y solo se vincula si lo pulsa.', [
                'type' => 'object', 'properties' => ['plate' => ['type' => 'string', 'description' => 'Placa que dijo el propietario.']], 'required' => ['plate'],
            ]),
            ToolResult::fn(self::PROPOSE_UNLINK, 'Propone quitar un vehículo vinculado (p. ej. lo vendió). Se confirma con botón.', [
                'type' => 'object', 'properties' => ['plate' => $plate], 'required' => ['plate'],
            ]),
            ToolResult::fn(self::PROPOSE_RECORD, 'Propone REGISTRAR un trabajo, reparación, cambio de componente, compra de repuesto o revisión hecho FUERA de los talleres de la plataforma. NO guarda: el sistema envía la vista previa y solo se guarda con «Confirmar». Queda como declarado por el propietario (no verificado).', [
                'type' => 'object',
                'properties' => ['plate' => $plate, ...$recordFields],
                'required' => ['plate'],
            ]),
            ToolResult::fn(self::PROPOSE_RECORD_CORRECTION, 'Propone corregir uno de SUS registros (record_id de get_my_vehicle_history, source owner_reported). Envía solo los campos que cambian. Las órdenes de talleres no se pueden modificar.', [
                'type' => 'object',
                'properties' => ['record_id' => ['type' => 'integer'], ...$recordFields],
                'required' => ['record_id'],
            ]),
            ToolResult::fn(self::PROPOSE_RECORD_DELETION, 'Propone eliminar uno de SUS registros (record_id). Se confirma con botón; queda constancia.', [
                'type' => 'object', 'properties' => ['record_id' => ['type' => 'integer']], 'required' => ['record_id'],
            ]),
            ToolResult::fn(self::LIST_REMINDERS, 'Sus recordatorios de mantenimiento (activos y desactivados; con include_closed también enviados y cancelados).', [
                'type' => 'object',
                'properties' => ['plate' => $plate, 'include_closed' => ['type' => 'boolean']],
            ]),
            ToolResult::fn(self::PROPOSE_REMINDER, 'Propone CREAR un recordatorio para un vehículo vinculado, por fecha y/o kilometraje que el propietario indique. NO lo crea: se confirma con botón. Nunca calcules ni inventes intervalos: sin fecha ni kilometraje queda sin programar.', [
                'type' => 'object',
                'properties' => [
                    'plate' => $plate,
                    'title' => ['type' => 'string', 'description' => 'Qué recordar, p. ej. «Cambio de aceite».'],
                    'due_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD, solo si la dijo o se deduce sin duda de lo que dijo.'],
                    'due_mileage' => ['type' => 'integer', 'description' => 'Kilometraje, solo si lo dijo.'],
                    'based_on_record_id' => ['type' => 'integer', 'description' => 'Registro suyo en que se basa, si aplica.'],
                ],
                'required' => ['plate', 'title'],
            ]),
            ToolResult::fn(self::PROPOSE_REMINDER_CHANGE, 'Propone cambiar qué, la fecha o el kilometraje de uno de sus recordatorios. Envía solo lo que cambia (null quita la fecha o el kilometraje). Se confirma con botón.', [
                'type' => 'object',
                'properties' => [
                    'reminder_id' => ['type' => 'integer'],
                    'title' => ['type' => 'string'],
                    'due_date' => ['type' => ['string', 'null']],
                    'due_mileage' => ['type' => ['integer', 'null']],
                ],
                'required' => ['reminder_id'],
            ]),
            ToolResult::fn(self::PROPOSE_REMINDER_CANCELLATION, 'Propone cancelar definitivamente uno de sus recordatorios. Se confirma con botón.', [
                'type' => 'object', 'properties' => ['reminder_id' => ['type' => 'integer']], 'required' => ['reminder_id'],
            ]),
            ToolResult::fn(self::SET_REMINDER_ACTIVE, 'Desactiva (active=false) o reactiva (active=true) uno de sus recordatorios. Se aplica de inmediato y es reversible.', [
                'type' => 'object',
                'properties' => ['reminder_id' => ['type' => 'integer'], 'active' => ['type' => 'boolean']],
                'required' => ['reminder_id', 'active'],
            ]),
        ];
    }

    public function instructions(): string
    {
        // También el contexto del prompt respeta la autorización vigente: sin acceso no se leen sus vehículos.
        try {
            $vehicles = $this->vehicles->linkedVehicles($this->access->authorize($this->owner))->pluck('plate')->implode(', ');
        } catch (OwnerException $e) {
            return "### PROPIETARIO SIN ACCESO\n- {$e->getMessage()} No consultes ni prometas datos: explica esto y, si pregunta, que el acceso depende de la plataforma.";
        }

        return <<<TXT
### PROPIETARIO REGISTRADO
- Solo accede a los vehículos que VINCULÓ y confirmó con botón. Vehículos vinculados ahora: {$this->orNone($vehicles)}.
- Si pregunta por un vehículo que no está vinculado, dile que primero debe vincularlo y usa propose_vehicle_link con la placa que él diga. Conocer una placa no da acceso a trabajos de otras personas: con el vínculo verá solo las órdenes de talleres en que su número figura como cliente y lo que él registre. No prometas más.
- Para consultar vehículos, historial, trabajos, repuestos, gastos o recordatorios usa SIEMPRE las tools en ESTE turno y responde solo con lo que devuelven. No inventes trabajos, fechas, kilometrajes, costos ni talleres. Para sumar usa workshop_total_known y owner_total_known; si hay entradas sin valor, dilo.
- Distingue SIEMPRE la procedencia con source_label: «Reportado por el taller X» o «Registrado por ti (no verificado)». Nunca presentes un registro del propietario como trabajo de un taller ni como verificado por la plataforma.
- Usa status_label en las órdenes: una orden «Abierta» es una intervención en curso; no presentes sus trabajos como terminados.
- Si tiene un solo vehículo vinculado, úsalo cuando no diga la placa. Si tiene varios y no queda claro cuál, pregúntale cuál (lista las placas) antes de proponer nada.

### REGISTRAR TRABAJOS O COMPRAS EXTERNOS
- Cuando cuente un trabajo, reparación, cambio de componente, revisión o compra de repuesto hecho fuera de la plataforma («me cambiaron las pastillas en el taller X», «compré una batería en Y», «ayer le hicieron cambio de aceite», «yo mismo hice el mantenimiento»), usa propose_maintenance_record con lo que dijo.
- Imprescindibles: vehículo, tipo, fecha y qué se hizo o compró. Si falta alguno, pregunta SOLO por ese dato. No pidas los opcionales (taller o establecimiento, kilometraje, valor, observaciones) y nunca los inventes.
- El sistema envía la vista previa con «Confirmar» y «Cancelar»: esa es la respuesta. Nunca digas que quedó guardado: solo se guarda si pulsa «Confirmar».
- Para corregir o eliminar uno de SUS registros usa propose_record_correction o propose_record_deletion con su record_id. Las órdenes de los talleres no se pueden modificar por aquí: si lo pide, explícalo.

### RECORDATORIOS
- Para ver sus recordatorios usa list_my_reminders. Para crear uno, propose_reminder con la fecha y/o el kilometraje que él indique; no calcules intervalos ni fechas que no dijo. Si no da fecha ni kilometraje, pregúntale cuándo quiere el aviso; si no lo sabe, se puede guardar sin programar.
- Cambiar o cancelar: propose_reminder_change o propose_reminder_cancellation (se confirman con botón). Desactivar o reactivar: set_reminder_active (inmediato).
- Los recordatorios por fecha se envían por WhatsApp ese día por la mañana; los de kilometraje se avisan cuando registre un kilometraje que lo alcance.

### RESPUESTAS DEL SISTEMA
- Si una tool devuelve reply_rule, el sistema ya envió el mensaje de esa acción: no lo repitas ni lo confirmes.
- Si una tool devuelve un error, explica su mensaje y pide solo lo necesario. Nunca afirmes que se hizo algo que una tool no confirmó.
TXT;
    }

    public function execute(string $name, string $argumentsJson): array
    {
        $args = ToolResult::decode($argumentsJson);

        if ($args === null) {
            return ToolResult::error('invalid_arguments', 'Argumentos inválidos.');
        }

        try {
            // Autorización central: en CADA operación, con el contacto actual.
            $owner = $this->access->authorize($this->owner);

            return match ($name) {
                self::LIST_MY_VEHICLES => ToolResult::ok([
                    'vehicles' => $this->vehicles->linkedVehicles($owner)->map(fn (Vehicle $v) => ['plate' => $v->plate, 'vehicle' => $v->description()])->all(),
                    'suggested_plates' => $this->vehicles->suggestions($owner),
                ]),
                self::GET_MY_HISTORY => ToolResult::ok($this->history->history(
                    $owner,
                    filled($args['plate'] ?? null) ? $this->vehicles->linkedVehicle($owner, (string) $args['plate']) : null,
                    array_intersect_key($args, array_flip(['source', 'date_from', 'date_to', 'limit', 'offset'])),
                )),
                self::PROPOSE_LINK => $this->proposeLink($owner, $args),
                self::PROPOSE_UNLINK => $this->propose($owner, OwnerDraft::KIND_UNLINK_VEHICLE, ['plate' => $this->vehicles->linkedVehicle($owner, $args['plate'] ?? null)->plate]),
                self::PROPOSE_RECORD => $this->proposeRecord($owner, $args),
                self::PROPOSE_RECORD_CORRECTION => $this->proposeRecordCorrection($owner, $args),
                self::PROPOSE_RECORD_DELETION => $this->proposeRecordDeletion($owner, $args),
                self::LIST_REMINDERS => $this->listReminders($owner, $args),
                self::PROPOSE_REMINDER => $this->proposeReminder($owner, $args),
                self::PROPOSE_REMINDER_CHANGE => $this->proposeReminderChange($owner, $args),
                self::PROPOSE_REMINDER_CANCELLATION => $this->proposeReminderCancellation($owner, $args),
                self::SET_REMINDER_ACTIVE => $this->setReminderActive($owner, $args),
                default => ToolResult::error('unknown_tool', "Tool desconocida: {$name}"),
            };
        } catch (OwnerException $e) {
            return ToolResult::error($e->errorCode, $e->getMessage(), $e->errors);
        }
    }

    /** Envía al terminar la respuesta las vistas previas de las propuestas de este turno. */
    public function finish(): ?string
    {
        $ids = array_unique($this->previewIds);
        $this->previewIds = [];
        $failed = false;

        foreach ($ids as $id) {
            $draft = OwnerDraft::where('contact_id', $this->owner->id)->find($id);

            if (!$draft?->isPending()) {
                continue;
            }

            $this->drafts->sendPreview($draft, $this->owner->phone) ? $this->ownReply = true : $failed = true;
        }

        return $failed ? self::PREVIEW_FAILED_NOTICE : null;
    }

    public function deliveredOwnReply(): bool
    {
        return $this->ownReply;
    }

    /** @throws OwnerException */
    private function proposeLink(Contact $owner, array $args): array
    {
        $plate = $this->vehicles->validatePlate($args['plate'] ?? null);

        if ($this->vehicles->isLinked($owner, $plate)) {
            return ToolResult::ok(['status' => 'already_linked', 'message' => "El vehículo {$plate} ya está vinculado a tu número."]);
        }

        return $this->propose($owner, OwnerDraft::KIND_LINK_VEHICLE, ['plate' => $plate]);
    }

    /** @throws OwnerException */
    private function proposeRecord(Contact $owner, array $args): array
    {
        $vehicle = $this->vehicles->linkedVehicle($owner, $args['plate'] ?? null);

        return $this->propose($owner, OwnerDraft::KIND_CREATE_RECORD, [
            'plate' => $vehicle->plate,
            'record' => $this->records->validate($args),
        ]);
    }

    /** @throws OwnerException */
    private function proposeRecordCorrection(Contact $owner, array $args): array
    {
        $record = $this->records->own($owner, $args['record_id'] ?? null);
        $this->vehicles->linkedVehicle($owner, $record->vehicle->plate);
        $changes = $this->records->validate(array_diff_key($args, ['record_id' => true, 'plate' => true]), partial: true);
        $before = $this->records->snapshot($record);
        $changes = array_filter($changes, fn ($value, $field) => $value !== ($before[$field] ?? null), ARRAY_FILTER_USE_BOTH);

        if ($changes === []) {
            throw new OwnerException('no_changes', "No hay cambios respecto al registro #{$record->id}.");
        }

        return $this->propose($owner, OwnerDraft::KIND_UPDATE_RECORD, [
            'record_id' => $record->id,
            'revision' => $record->revision,
            'plate' => $record->vehicle->plate,
            'before' => $before,
            'changes' => $changes,
        ]);
    }

    /** @throws OwnerException */
    private function proposeRecordDeletion(Contact $owner, array $args): array
    {
        $record = $this->records->own($owner, $args['record_id'] ?? null);
        $this->vehicles->linkedVehicle($owner, $record->vehicle->plate);

        return $this->propose($owner, OwnerDraft::KIND_DELETE_RECORD, [
            'record_id' => $record->id,
            'revision' => $record->revision,
            'plate' => $record->vehicle->plate,
            'before' => $this->records->snapshot($record),
        ]);
    }

    /** @throws OwnerException */
    private function listReminders(Contact $owner, array $args): array
    {
        $vehicle = filled($args['plate'] ?? null) ? $this->vehicles->linkedVehicle($owner, (string) $args['plate']) : null;

        return ToolResult::ok(['reminders' => $this->reminders->listFor($owner, $vehicle, (bool) ($args['include_closed'] ?? false))
            ->map(fn (OwnerReminder $r) => [
                'reminder_id' => $r->id,
                'plate' => $r->vehicle->plate,
                'title' => $r->title,
                'due_date' => $r->due_date?->format('Y-m-d'),
                'due_mileage' => $r->due_mileage,
                'status' => $r->status,
                'status_label' => $r->statusLabel(),
                'schedule' => $this->drafts->scheduleText($r),
            ])->all()]);
    }

    /** @throws OwnerException */
    private function proposeReminder(Contact $owner, array $args): array
    {
        $vehicle = $this->vehicles->linkedVehicle($owner, $args['plate'] ?? null);
        $data = $this->reminders->validate(array_intersect_key($args, array_flip(['title', 'due_date', 'due_mileage'])));

        if (filled($args['based_on_record_id'] ?? null)) {
            $data['based_on_record_id'] = $this->records->own($owner, $args['based_on_record_id'])->id;
        }

        return $this->propose($owner, OwnerDraft::KIND_CREATE_REMINDER, ['plate' => $vehicle->plate, 'reminder' => $data]);
    }

    /** @throws OwnerException */
    private function proposeReminderChange(Contact $owner, array $args): array
    {
        $reminder = $this->reminders->own($owner, $args['reminder_id'] ?? null);
        $this->vehicles->linkedVehicle($owner, $reminder->vehicle->plate);
        $before = $this->reminders->snapshot($reminder);
        $changes = array_filter(
            $this->reminders->validate(array_intersect_key($args, array_flip(['title', 'due_date', 'due_mileage'])), partial: true),
            fn ($value, $field) => $value !== ($before[$field] ?? null),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($changes === []) {
            throw new OwnerException('no_changes', "No hay cambios respecto al recordatorio #{$reminder->id}.");
        }

        if (!in_array($reminder->status, [OwnerReminder::ACTIVE, OwnerReminder::PAUSED], true)) {
            throw new OwnerException('closed', "El recordatorio #{$reminder->id} ya está " . mb_strtolower(OwnerReminder::STATUS_LABELS[$reminder->status]) . ': crea uno nuevo.');
        }

        return $this->propose($owner, OwnerDraft::KIND_UPDATE_REMINDER, [
            'reminder_id' => $reminder->id,
            'version' => $reminder->version,
            'plate' => $reminder->vehicle->plate,
            'before' => $before,
            'changes' => $changes,
        ]);
    }

    /** @throws OwnerException */
    private function proposeReminderCancellation(Contact $owner, array $args): array
    {
        $reminder = $this->reminders->own($owner, $args['reminder_id'] ?? null);

        if (!in_array($reminder->status, [OwnerReminder::ACTIVE, OwnerReminder::PAUSED], true)) {
            throw new OwnerException('closed', "El recordatorio #{$reminder->id} ya está " . mb_strtolower(OwnerReminder::STATUS_LABELS[$reminder->status]) . '.');
        }

        return $this->propose($owner, OwnerDraft::KIND_CANCEL_REMINDER, [
            'reminder_id' => $reminder->id,
            'version' => $reminder->version,
            'plate' => $reminder->vehicle->plate,
            'title' => $reminder->title,
        ]);
    }

    /** @throws OwnerException */
    private function setReminderActive(Contact $owner, array $args): array
    {
        $reminder = ($args['active'] ?? null) === true
            ? $this->reminders->resume($owner, $args['reminder_id'] ?? null, $this->messageId)
            : $this->reminders->pause($owner, $args['reminder_id'] ?? null, $this->messageId);

        return ToolResult::ok([
            'reminder_id' => $reminder->id,
            'status' => $reminder->status,
            'status_label' => OwnerReminder::STATUS_LABELS[$reminder->status],
            'message' => "Recordatorio #{$reminder->id}: " . mb_strtolower(OwnerReminder::STATUS_LABELS[$reminder->status]) . '. ' . $this->drafts->scheduleText($reminder),
        ]);
    }

    private function propose(Contact $owner, string $kind, array $data): array
    {
        $draft = $this->drafts->propose($owner, $kind, $data, $this->messageId);

        if ($draft->status !== OwnerDraft::PROPOSED) {
            return ToolResult::ok(['status' => 'already_decided', 'message' => 'Esa propuesta de este mensaje ya se decidió con su botón. No se repite.']);
        }

        $this->previewIds[] = $draft->id;

        return ToolResult::ok([
            'status' => 'preview_pending_confirmation',
            'saved' => false,
            'reply_rule' => 'El sistema envía la vista previa con «Confirmar» y «Cancelar»: esa es la respuesta. No digas que se guardó: solo se guarda si el propietario pulsa «Confirmar».',
        ]);
    }

    private function orNone(string $value): string
    {
        return $value !== '' ? $value : 'ninguno';
    }
}
