<?php

namespace App\Services\Workshop;

use App\Models\WhatsAppMessage;
use App\Models\WorkOrderDraft;
use App\Services\Conversations\ConversationContext;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\DB;

/**
 * Captura con aprobación: los datos propuestos (por la IA o el formulario)
 * quedan en un BORRADOR; la orden definitiva solo se crea cuando el
 * mecánico aprueba explícitamente la versión que vio.
 *
 * - Un mensaje nuevo SIEMPRE es una orden nueva: nunca se fusiona con un
 *   borrador existente. Por WhatsApp hay un borrador activo por mecánico;
 *   mientras exista, no se inicia otro (pending_draft).
 * - Un borrador solo cambia por una acción ligada a su id y versión
 *   vigente: completar los datos obligatorios que el sistema pidió
 *   (collecting) o corregir tras pulsar «Corregir» (correcting).
 * - Cada cambio sube la versión: aprobar o corregir una versión anterior
 *   se rechaza.
 * - Aprobar solo registra la orden. La declaración de autorización del
 *   informe y el envío son acciones posteriores e independientes.
 * - Aprobar dos veces devuelve la orden ya creada (referencia "draft:{id}").
 * - Taller y mecánico los fija el actor (backend); un borrador de WhatsApp
 *   solo lo decide el mecánico que lo propuso, por WhatsApp.
 */
class WorkOrderDraftService
{
    public const BUTTON_PREFIX = 'wod:';
    public const ACTION_APPROVE = 'ok';
    public const ACTION_CORRECT = 'edit';
    public const ACTION_REJECT = 'no';

    private const FIELD_LABELS = [
        'plate' => 'placa', 'service_date' => 'fecha', 'services' => 'trabajos', 'mileage' => 'kilometraje',
        'customer_phone' => 'teléfono del cliente', 'customer_name' => 'nombre del cliente', 'brand' => 'marca',
        'model' => 'modelo', 'year' => 'año', 'notes' => 'observaciones', 'next_service_date' => 'fecha del próximo mantenimiento',
        'next_service_mileage' => 'kilometraje del próximo mantenimiento',
    ];

    public function __construct(
        private readonly WorkOrderService $orders,
    ) {}

    /** Borrador activo del actor (uno por mecánico en WhatsApp); vence los viejos. */
    public function activeFor(WorkOrderActor $actor): ?WorkOrderDraft
    {
        $this->expireStale($actor);

        return WorkOrderDraft::withoutGlobalScope('store')
            ->where('store_id', $actor->store->id)
            ->where('channel', $actor->channel)
            ->where('store_manager_id', $actor->manager?->id)
            ->where('user_id', $actor->user?->id)
            ->active()
            ->latest('id')
            ->first();
    }

    /**
     * Nueva propuesta. Por WhatsApp, si el mecánico ya tiene un borrador
     * activo se rechaza (salvo el reproceso idéntico del mismo mensaje).
     *
     * @throws WorkOrderException
     */
    public function propose(WorkOrderActor $actor, array $input): DraftProposal
    {
        $evaluation = $this->evaluate($actor, $input);

        return DB::transaction(function () use ($actor, $evaluation) {
            if ($actor->isWhatsapp() && ($active = $this->activeFor($actor))) {
                // Reproceso del mismo mensaje con la misma propuesta: idempotente.
                if ($actor->reference !== null && $active->last_source_reference === $actor->reference && $active->data_hash === $evaluation['hash']) {
                    return new DraftProposal($active, false, $evaluation['missing'], $evaluation['errors']);
                }

                throw new WorkOrderException('pending_draft', 'Hay una propuesta pendiente (' . $this->describe($active) . '). Debe aprobarse o cancelarse antes de registrar otra orden; un mensaje nuevo no se mezcla con ella.');
            }

            $draft = new WorkOrderDraft([
                'store_id' => $actor->store->id,
                'store_manager_id' => $actor->manager?->id,
                'user_id' => $actor->user?->id,
                'channel' => $actor->channel,
                'version' => 0,
            ]);

            return $this->store($draft, $actor, $evaluation);
        });
    }

    /**
     * Marca la versión vigente como "en corrección" tras pulsar «Corregir».
     * Solo entonces se acepta una corrección de sus datos.
     *
     * @throws WorkOrderException
     */
    public function startCorrection(WorkOrderDraft $draft, int $version, WorkOrderActor $actor): WorkOrderDraft
    {
        return DB::transaction(function () use ($draft, $version, $actor) {
            $draft = $this->lockedDraft($draft, $actor);
            $this->assertCurrent($draft, $version);

            if ($draft->status === WorkOrderDraft::PROPOSED) {
                $draft->forceFill(['status' => WorkOrderDraft::CORRECTING])->save();
            } elseif ($draft->status !== WorkOrderDraft::CORRECTING) {
                throw new WorkOrderException('incomplete', 'A esa propuesta le faltan datos: envía lo que se pidió.');
            }

            return $draft;
        });
    }

    /**
     * Cambia los datos de UN borrador identificado por id y versión vigente.
     * Por WhatsApp solo se acepta si:
     * - está en corrección (el mecánico pulsó «Corregir»): cualquier dato, o
     * - el sistema pidió datos (collecting): SOLO los obligatorios que faltan
     *   o los inválidos (ver requestedFields); ni opcionales no pedidos ni
     *   trabajos nuevos o distintos a los capturados.
     * Por el panel, el formulario del borrador es la acción explícita.
     *
     * @throws WorkOrderException
     */
    public function revise(WorkOrderDraft $draft, int $version, WorkOrderActor $actor, array $changes): DraftProposal
    {
        return DB::transaction(function () use ($draft, $version, $actor, $changes) {
            $draft = $this->lockedDraft($draft, $actor);
            $this->assertCurrent($draft, $version);

            $allowed = $actor->isWhatsapp()
                ? [WorkOrderDraft::COLLECTING, WorkOrderDraft::CORRECTING]
                : [WorkOrderDraft::COLLECTING, WorkOrderDraft::PROPOSED];

            if (!in_array($draft->status, $allowed, true)) {
                throw new WorkOrderException('correction_not_requested', 'Para cambiar la propuesta pulsa «Corregir» en su vista previa vigente.');
            }

            $changes = array_intersect_key($changes, array_flip(WorkOrderService::FIELDS));
            $evaluation = $this->evaluate($actor, array_replace($draft->data, $changes));

            if ($actor->isWhatsapp() && $draft->status === WorkOrderDraft::COLLECTING) {
                $this->assertOnlyRequested($draft, $actor, $changes, $evaluation['data']);
            }

            return $this->store($draft, $actor, $evaluation);
        });
    }

    /**
     * Aprobación explícita de la versión $version: SOLO registra la orden.
     *
     * @throws WorkOrderException
     */
    public function approve(WorkOrderDraft $draft, int $version, WorkOrderActor $actor): DraftDecision
    {
        [$decision, $draft, $order] = DB::transaction(function () use ($draft, $version, $actor) {
            $draft = $this->lockedDraft($draft, $actor);

            if ($draft->status === WorkOrderDraft::APPROVED) {
                return [DraftDecision::ALREADY_APPROVED, $draft, $draft->workOrder()->withoutGlobalScope('store')->first()];
            }

            $this->assertCurrent($draft, $version);

            // En corrección aún se puede aprobar la MISMA versión mostrada (sin cambios).
            if (!in_array($draft->status, [WorkOrderDraft::PROPOSED, WorkOrderDraft::CORRECTING], true)) {
                throw new WorkOrderException('incomplete', 'A la propuesta le faltan datos obligatorios.');
            }

            $result = $this->orders->register($actor->withReference("draft:{$draft->id}"), $draft->data);

            $draft->forceFill([
                'status' => WorkOrderDraft::APPROVED,
                'work_order_id' => $result->order->id,
                'decided_at' => now(),
            ])->save();

            return [DraftDecision::APPROVED, $draft, $result->order];
        });

        return new DraftDecision($decision, $draft, $order);
    }

    /** @throws WorkOrderException */
    public function reject(WorkOrderDraft $draft, ?int $version, WorkOrderActor $actor): DraftDecision
    {
        $draft = DB::transaction(function () use ($draft, $version, $actor) {
            $draft = $this->lockedDraft($draft, $actor);

            if ($draft->status === WorkOrderDraft::REJECTED) {
                return $draft;
            }
            if ($draft->status === WorkOrderDraft::APPROVED) {
                throw new WorkOrderException('already_approved', 'Esa propuesta ya fue aprobada; la orden existe.');
            }
            // Cancelar no exige la versión vigente (no escribe datos).
            if ($version !== null && !$draft->isActive()) {
                throw new WorkOrderException('draft_closed', 'Esa propuesta venció.');
            }

            $draft->forceFill(['status' => WorkOrderDraft::REJECTED, 'decided_at' => now()])->save();

            return $draft;
        });

        return new DraftDecision(DraftDecision::REJECTED, $draft);
    }

    /** Vista previa generada por el backend a partir de los datos guardados (no por la IA). */
    public function previewText(WorkOrderDraft $draft): string
    {
        $d = $draft->data;
        $money = fn ($v) => '$' . number_format((float) $v, 0, ',', '.');
        $vehicle = trim(implode(' ', array_filter([$d['brand'] ?? null, $d['model'] ?? null, $d['year'] ?? null])));

        $lines = ["📋 *Vista previa de la orden* (propuesta {$draft->id}, versión {$draft->version})"];
        $lines[] = 'Placa: ' . ($d['plate'] ?? '—') . ($vehicle !== '' ? " ({$vehicle})" : '');
        $lines[] = 'Fecha: ' . $d['service_date'];
        $lines[] = 'Kilometraje: ' . (isset($d['mileage']) ? number_format($d['mileage'], 0, ',', '.') . ' km' : '—');
        $lines[] = 'Trabajos:';

        $total = null;
        foreach ($d['services'] ?? [] as $i => $service) {
            $lines[] = ($i + 1) . '. ' . $service['description'] . ($service['cost'] !== null ? ': ' . $money($service['cost']) : '');
            if ($service['cost'] !== null) {
                $total = ($total ?? 0) + $service['cost'];
            }
        }
        if (($d['services'] ?? []) === []) {
            $lines[] = '—';
        }

        $lines[] = 'Total: ' . ($total !== null ? $money($total) : '—');
        $lines[] = 'Cliente: ' . ($d['customer_name'] ?? '—') . ' / ' . ($d['customer_phone'] ?? 'sin teléfono (el informe quedará pendiente)');
        $lines[] = 'Observaciones: ' . ($d['notes'] ?? '—');

        $next = array_filter([$d['next_service_date'] ?? null, isset($d['next_service_mileage']) ? number_format($d['next_service_mileage'], 0, ',', '.') . ' km' : null]);
        $lines[] = 'Próximo mantenimiento: ' . ($next ? implode(' o ', $next) : '—');

        return implode("\n", $lines);
    }

    /** Botones de decisión de la versión vigente (id => título). */
    public function buttons(WorkOrderDraft $draft): array
    {
        $id = fn (string $action) => self::BUTTON_PREFIX . "{$action}:{$draft->id}:{$draft->version}";

        return [$id(self::ACTION_APPROVE) => 'Aprobar', $id(self::ACTION_CORRECT) => 'Corregir', $id(self::ACTION_REJECT) => 'Cancelar'];
    }

    /**
     * Envía al mecánico (WhatsApp) la vista previa vigente con sus botones y
     * la guarda en el historial del taller. No cambia el borrador.
     * - proposed / correcting: Aprobar, Corregir, Cancelar.
     * - collecting: qué datos faltan y solo «Cancelar».
     * Si el texto no cabe en un mensaje interactivo va en dos partes; si la
     * primera falla no se envían los botones (no se aprueba sin ver los
     * datos). Devuelve true solo si llegaron los botones.
     */
    public function sendPreview(WorkOrderDraft $draft, string $phone): bool
    {
        $preview = $this->previewText($draft);

        if ($draft->status === WorkOrderDraft::COLLECTING) {
            $id = self::BUTTON_PREFIX . self::ACTION_REJECT . ":{$draft->id}:{$draft->version}";
            $question = 'Falta: ' . $this->fieldLabels($this->requestedFields($draft, $draft->store)) . ".
Envíame solo ese dato o pulsa «Cancelar» si es otra orden.";
            $buttons = [$id => 'Cancelar'];
        } else {
            $question = "¿Registrar esta orden?
«Aprobar» solo registra la orden: el informe al cliente se autoriza y se envía después, por separado.
«Corregir» te pedirá el cambio y generará una nueva versión para aprobar.";
            $buttons = $this->buttons($draft);
        }

        $context = ConversationContext::workshop($draft->store_id);
        $body = $preview . "

" . $question;

        if (mb_strlen($body) > WhatsAppService::MAX_INTERACTIVE_BODY) {
            $first = $this->save($context, $phone, $preview);

            if (!WhatsAppService::sendMessage($phone, $preview, $first->id)) {
                return $this->deliveryFailed($draft, $first, 'text');
            }

            $body = $question;
        }

        $message = $this->save($context, $phone, $body);

        return WhatsAppService::sendButtons($phone, $body, $buttons, $message->id)
            ?: $this->deliveryFailed($draft, $message, 'buttons');
    }

    private function deliveryFailed(WorkOrderDraft $draft, WhatsAppMessage $message, string $part): bool
    {
        $message->update(['delivery_status' => 'failed']);

        \Illuminate\Support\Facades\Log::warning('WORK_ORDER_PREVIEW_NOT_DELIVERED', [
            'draft_id' => $draft->id,
            'version' => $draft->version,
            'part' => $part,
        ]);

        return false;
    }

    /** Resumen corto para mensajes: "#12 v2, placa ABC123". */
    public function describe(WorkOrderDraft $draft): string
    {
        return "#{$draft->id} versión {$draft->version}" . (filled($draft->data['plate'] ?? null) ? ", placa {$draft->data['plate']}" : '');
    }

    /** @return array{action: string, draft_id: int, version: int}|null */
    public static function parseButton(string $replyId): ?array
    {
        if (!preg_match('/^wod:(ok|edit|no):(\d+):(\d+)$/', $replyId, $m)) {
            return null;
        }

        return ['action' => $m[1], 'draft_id' => (int) $m[2], 'version' => (int) $m[3]];
    }

    /**
     * Datos que el sistema está pidiendo para un borrador en collecting:
     * obligatorios vacíos (placa, trabajos) e inválidos. Es lo único que un
     * mensaje posterior puede completar.
     *
     * @return list<string>  claves de campo
     */
    public function requestedFields(WorkOrderDraft $draft, \App\Models\Store $store): array
    {
        $fields = [];
        if (blank($draft->data['plate'] ?? null)) {
            $fields[] = 'plate';
        }
        if (($draft->data['services'] ?? []) === []) {
            $fields[] = 'services';
        }

        return array_values(array_unique([...$fields, ...$this->orders->inspect($store, $draft->data)['invalid']]));
    }

    /** @param  list<string>  $fields */
    public function fieldLabels(array $fields): string
    {
        return implode(', ', array_map(fn ($f) => self::FIELD_LABELS[$f] ?? $f, $fields));
    }

    /**
     * @throws WorkOrderException si el cambio toca algo no pedido
     */
    private function assertOnlyRequested(WorkOrderDraft $draft, WorkOrderActor $actor, array $changes, array $newData): void
    {
        $requested = $this->requestedFields($draft, $actor->store);

        // Solo cuentan los campos enviados cuyo valor normalizado cambia. Se
        // compara la forma JSON: lo guardado vuelve de la columna json con
        // 80000.0 como 80000 (repetir un dato igual no es un cambio).
        $touched = array_values(array_filter(
            array_keys($changes),
            fn ($field) => json_encode($newData[$field] ?? null) !== json_encode($draft->data[$field] ?? null),
        ));

        $blocked = array_diff($touched, $requested);

        // Trabajos inválidos ya capturados: se corrigen, pero sin agregar ni quitar.
        if (in_array('services', $touched, true) && ($draft->data['services'] ?? []) !== []
            && count($newData['services']) !== count($draft->data['services'])) {
            $blocked[] = 'services';
        }

        if ($blocked !== []) {
            throw new WorkOrderException('not_requested', 'Solo se pueden completar los datos pedidos (' . $this->fieldLabels($requested) . '). No se cambió nada: el mensaje incluía ' . $this->fieldLabels(array_values(array_unique($blocked))) . '. Si es otra orden, cancela la propuesta pendiente primero.');
        }
    }

    /** @return array{data: array, hash: string, missing: list<string>, errors: list<string>} */
    private function evaluate(WorkOrderActor $actor, array $input): array
    {
        $inspection = $this->orders->inspect($actor->store, $input);

        return [...$inspection, 'hash' => hash('sha256', json_encode($inspection['data']))];
    }

    private function store(WorkOrderDraft $draft, WorkOrderActor $actor, array $evaluation): DraftProposal
    {
        $complete = $evaluation['missing'] === [] && $evaluation['errors'] === [];
        $status = $complete ? WorkOrderDraft::PROPOSED : WorkOrderDraft::COLLECTING;

        // Mismo contenido: sin nueva versión (la vista previa vigente sigue valiendo).
        if ($draft->exists && $draft->data_hash === $evaluation['hash']) {
            $draft->forceFill(['status' => $status, 'last_source_reference' => $actor->reference ?? $draft->last_source_reference])->save();

            return new DraftProposal($draft, false, $evaluation['missing'], $evaluation['errors']);
        }

        $draft->fill([
            'data' => $evaluation['data'],
            'data_hash' => $evaluation['hash'],
            'status' => $status,
            'last_source_reference' => $actor->reference,
            'expires_at' => now()->addHours(WorkOrderDraft::TTL_HOURS),
        ]);
        $draft->version++;
        $draft->save();

        return new DraftProposal($draft, true, $evaluation['missing'], $evaluation['errors']);
    }

    private function save(ConversationContext $context, string $phone, string $content): WhatsAppMessage
    {
        return WhatsAppMessage::create([...$context->attributes(), 'customer_phone' => $phone, 'role' => 'assistant', 'content' => $content]);
    }

    /** @throws WorkOrderException */
    private function lockedDraft(WorkOrderDraft $draft, WorkOrderActor $actor): WorkOrderDraft
    {
        $draft = WorkOrderDraft::withoutGlobalScope('store')->lockForUpdate()->find($draft->id)
            ?? throw new WorkOrderException('not_found', 'Propuesta no encontrada.');

        $this->assertOwnDraft($draft, $actor);

        return $draft;
    }

    /** @throws WorkOrderException */
    private function assertCurrent(WorkOrderDraft $draft, int $version): void
    {
        if (!$draft->isActive()) {
            throw new WorkOrderException('draft_closed', 'Esa propuesta ya fue aprobada, cancelada o venció.');
        }

        if ($version !== $draft->version) {
            throw new WorkOrderException('stale_version', 'Esa vista previa ya no es la vigente (la propuesta cambió): revisa la versión actual.');
        }
    }

    /**
     * Mismo taller y mismo canal; por WhatsApp, además, solo el mecánico
     * que la propuso. Un usuario del panel no decide borradores de WhatsApp.
     *
     * @throws WorkOrderException
     */
    private function assertOwnDraft(WorkOrderDraft $draft, WorkOrderActor $actor): void
    {
        $own = $draft->store_id === $actor->store->id
            && $draft->channel === $actor->channel
            && (!$actor->isWhatsapp() || $draft->store_manager_id === $actor->manager?->id);

        if (!$own) {
            throw new WorkOrderException('not_found', 'Propuesta no encontrada.');
        }
    }

    private function expireStale(WorkOrderActor $actor): void
    {
        WorkOrderDraft::withoutGlobalScope('store')
            ->where('store_id', $actor->store->id)
            ->whereIn('status', WorkOrderDraft::ACTIVE)
            ->where('expires_at', '<=', now())
            ->update(['status' => WorkOrderDraft::EXPIRED, 'updated_at' => now()]);
    }
}
