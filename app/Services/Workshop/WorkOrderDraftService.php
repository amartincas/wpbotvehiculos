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
 *   borrador existente. Un mecánico puede tener varias propuestas
 *   pendientes a la vez (también de la misma placa), cada una con su id,
 *   versión, vencimiento y estado; ninguna cancela ni pisa a otra.
 * - Un borrador solo cambia por una acción ligada a su id y versión
 *   vigente: completar los datos obligatorios que el sistema pidió
 *   (collecting) o corregir tras pulsar «Corregir» (correcting).
 * - Por WhatsApp, un solo borrador acepta cambios por mensaje en cada
 *   momento (focusFor): el que está en corrección o, si no hay, el más
 *   reciente si le faltan datos. Así un mensaje posterior no termina en
 *   otra propuesta. Los botones actúan siempre sobre su propio borrador.
 * - Cada cambio sube la versión: aprobar o corregir una versión anterior
 *   se rechaza.
 * - Aprobar ABRE la orden (status open; los trabajos son opcionales): nunca
 *   la finaliza. Finalizar es otra acción explícita (WorkOrderService::finalize).
 *   La declaración de autorización del informe y el envío son posteriores e
 *   independientes; el envío exige la orden finalizada.
 * - Si el taller ya tiene órdenes abiertas de esa placa, abrir otra exige
 *   confirmarlo («Abrir otra»): se permiten varias, nunca por descuido.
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
    /** Abrir aunque ya haya órdenes abiertas de la misma placa (confirmación explícita). */
    public const ACTION_OPEN_ANOTHER = 'another';

    /** Propuestas pendientes que se listan (estado para la IA, ver propuestas). */
    public const MAX_LISTED = 10;

    private const FIELD_LABELS = [
        'plate' => 'placa', 'service_date' => 'fecha', 'services' => 'trabajos', 'mileage' => 'kilometraje',
        'customer_phone' => 'teléfono del cliente', 'customer_name' => 'nombre del cliente', 'brand' => 'marca',
        'model' => 'modelo', 'year' => 'año', 'notes' => 'observaciones', 'next_service_date' => 'fecha del próximo mantenimiento',
        'next_service_mileage' => 'kilometraje del próximo mantenimiento',
    ];

    public function __construct(
        private readonly WorkOrderService $orders,
    ) {}

    /** Borrador activo más reciente del actor; vence los viejos. */
    public function activeFor(WorkOrderActor $actor): ?WorkOrderDraft
    {
        return $this->activeQuery($actor)->latest('id')->first();
    }

    /**
     * Propuestas activas del actor, las más recientes primero.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, WorkOrderDraft>
     */
    public function activeListFor(WorkOrderActor $actor, int $limit = self::MAX_LISTED): \Illuminate\Database\Eloquent\Collection
    {
        return $this->activeQuery($actor)->latest('id')->limit($limit)->get();
    }

    /** Propuesta activa de ESTE actor con ese id (null si no es suya, venció o se decidió). */
    public function activeById(WorkOrderActor $actor, int $id): ?WorkOrderDraft
    {
        return $this->activeQuery($actor)->whereKey($id)->first();
    }

    /**
     * La única propuesta que acepta cambios por MENSAJE (WhatsApp): la que
     * está en corrección; si no hay, la más reciente si le faltan datos; si
     * no, la propuesta con vista previa (proposed) solo cuando es la ÚNICA
     * pendiente del mecánico (sin ambigüedad sobre cuál corrige). Cualquier
     * otra solo cambia con sus botones.
     */
    public function focusFor(WorkOrderActor $actor): ?WorkOrderDraft
    {
        $correcting = $this->activeQuery($actor)->where('status', WorkOrderDraft::CORRECTING)->latest('id')->first();

        if ($correcting) {
            return $correcting;
        }

        $pending = $this->activeQuery($actor)->latest('id')->limit(2)->get();
        $latest = $pending->first();

        return match (true) {
            $latest?->status === WorkOrderDraft::COLLECTING => $latest,
            $latest?->status === WorkOrderDraft::PROPOSED && $pending->count() === 1 => $latest,
            default => null,
        };
    }

    /**
     * Nueva propuesta, independiente de las que el mecánico ya tenga
     * pendientes (no las cancela ni las modifica). El reproceso del mismo
     * mensaje con la misma propuesta devuelve la ya creada (idempotente).
     *
     * @throws WorkOrderException
     */
    public function propose(WorkOrderActor $actor, array $input): DraftProposal
    {
        $evaluation = $this->evaluate($actor, $input);

        return DB::transaction(function () use ($actor, $evaluation) {
            if ($actor->isWhatsapp() && $actor->reference !== null) {
                $same = $this->activeQuery($actor)
                    ->where('last_source_reference', $actor->reference)
                    ->where('data_hash', $evaluation['hash'])
                    ->latest('id')
                    ->first();

                if ($same) {
                    return new DraftProposal($same, false, $evaluation['missing'], $evaluation['errors']);
                }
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

                // Una sola propuesta en corrección por mecánico: las demás
                // vuelven a «propuesta» con su misma versión y sus botones.
                $this->activeQuery($actor)
                    ->where('status', WorkOrderDraft::CORRECTING)
                    ->whereKeyNot($draft->id)
                    ->update(['status' => WorkOrderDraft::PROPOSED, 'updated_at' => now()]);
            } elseif ($draft->status !== WorkOrderDraft::CORRECTING) {
                throw new WorkOrderException('incomplete', 'A esa propuesta le faltan datos: envía lo que se pidió.');
            }

            return $draft;
        });
    }

    /**
     * Cambia los datos de UN borrador identificado por id y versión vigente.
     * Por WhatsApp solo se acepta en la propuesta EN FOCO (focusFor) si:
     * - está en corrección (el mecánico pulsó «Corregir») o con vista previa
     *   y es la única pendiente (corrección por mensaje): cualquier dato, o
     * - el sistema pidió datos (collecting): SOLO los obligatorios que faltan
     *   o los inválidos (ver requestedFields), más el nombre del cliente
     *   cuando se pidió el teléfono (dato relacionado); ni opcionales no
     *   pedidos ni trabajos nuevos o distintos a los capturados.
     * Cada cambio genera una versión nueva y una vista previa nueva: la
     * orden se sigue abriendo solo con su botón.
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
                ? [WorkOrderDraft::COLLECTING, WorkOrderDraft::PROPOSED, WorkOrderDraft::CORRECTING]
                : [WorkOrderDraft::COLLECTING, WorkOrderDraft::PROPOSED];

            if (!in_array($draft->status, $allowed, true)) {
                throw new WorkOrderException('correction_not_requested', 'Para cambiar la propuesta pulsa «Corregir» en su vista previa vigente.');
            }

            // Por mensaje solo cambia la propuesta en foco: un mensaje no
            // termina en otra de las pendientes.
            if ($actor->isWhatsapp() && $this->focusFor($actor)?->id !== $draft->id) {
                throw new WorkOrderException('not_in_focus', 'Hay varias propuestas pendientes y no se puede saber a cuál se refiere el cambio. No se cambió nada: pregunta al mecánico cuál y pídele pulsar «Corregir» en ESA vista previa; si es otra orden, se registra como una propuesta nueva.');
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
     * Aprobación explícita de la versión $version: ABRE la orden. Con órdenes
     * abiertas de la misma placa en el taller exige $openAnother (botón
     * «Abrir otra»); si no, open_order_exists. Concurrencia: el borrador
     * bloqueado serializa las aprobaciones y la referencia "draft:{id}" es única.
     *
     * @throws WorkOrderException
     */
    public function approve(WorkOrderDraft $draft, int $version, WorkOrderActor $actor, bool $openAnother = false): DraftDecision
    {
        [$decision, $draft, $order] = DB::transaction(function () use ($draft, $version, $actor, $openAnother) {
            $draft = $this->lockedDraft($draft, $actor);

            if ($draft->status === WorkOrderDraft::APPROVED) {
                return [DraftDecision::ALREADY_APPROVED, $draft, $draft->workOrder()->withoutGlobalScope('store')->first()];
            }

            $this->assertCurrent($draft, $version);

            // En corrección aún se puede aprobar la MISMA versión mostrada (sin cambios).
            if (!in_array($draft->status, [WorkOrderDraft::PROPOSED, WorkOrderDraft::CORRECTING], true)) {
                throw new WorkOrderException('incomplete', 'A la propuesta le faltan datos obligatorios.');
            }

            if (!$openAnother && ($open = $this->openOrdersFor($draft))->isNotEmpty()) {
                throw new WorkOrderException('open_order_exists', 'Ya hay ' . ($open->count() === 1 ? 'una orden abierta' : "{$open->count()} órdenes abiertas") . " de {$draft->data['plate']} ("
                    . $open->map(fn ($o) => "#{$o->id}")->implode(', ') . '). Si es otra intervención, confirma con «Abrir otra».');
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
                throw new WorkOrderException('already_approved', $this->closedMessage($draft) . ' Cancelar ya no aplica.');
            }
            // Cancelar no exige la versión vigente (no escribe datos).
            if ($version !== null && !$draft->isActive()) {
                throw new WorkOrderException('draft_closed', $this->closedMessage($draft));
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

        $lines = ["📋 *" . $this->proposalLabel($draft) . "* · versión {$draft->version} — Vista previa (todavía NO es una orden)"];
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

        if (($open = $this->openOrdersFor($draft))->isNotEmpty()) {
            $lines[] = '';
            $lines[] = "⚠️ Ya hay orden abierta de {$d['plate']}: " . $open->map(fn ($o) => "#{$o->id} (abierta el {$o->created_at->setTimezone($draft->store->localTimezone())->format('d/m')})")->implode(', ') . '. Abre otra solo si es una intervención distinta.';
        }

        return implode("\n", $lines);
    }

    /**
     * Órdenes ABIERTAS del taller del borrador con su misma placa (para
     * avisar y exigir «Abrir otra»). Nunca se elige ni se reutiliza una.
     */
    public function openOrdersFor(WorkOrderDraft $draft): \Illuminate\Support\Collection
    {
        $plate = $draft->data['plate'] ?? null;

        if (blank($plate)) {
            return collect();
        }

        return \App\Models\WorkOrder::withoutGlobalScope('store')
            ->where('store_id', $draft->store_id)
            ->open()
            ->whereHas('vehicle', fn ($q) => $q->where('plate', $plate))
            // La propia orden de este borrador (carrera de aprobación) no es «otra».
            ->where(fn ($q) => $q->whereNull('source_reference')->orWhere('source_reference', '!=', "draft:{$draft->id}"))
            ->orderBy('id')
            ->get(['id', 'created_at']);
    }

    /** Botones de decisión de la versión vigente (id => título). */
    public function buttons(WorkOrderDraft $draft): array
    {
        $id = fn (string $action) => self::BUTTON_PREFIX . "{$action}:{$draft->id}:{$draft->version}";

        $open = $this->openOrdersFor($draft)->isNotEmpty()
            ? [$id(self::ACTION_OPEN_ANOTHER) => 'Abrir otra']
            : [$id(self::ACTION_APPROVE) => 'Abrir orden'];

        return [...$open, $id(self::ACTION_CORRECT) => 'Corregir', $id(self::ACTION_REJECT) => 'Cancelar'];
    }

    /**
     * Envía al mecánico (WhatsApp) la vista previa vigente con sus botones y
     * la guarda en el historial del taller. No cambia el borrador.
     * - proposed / correcting: Abrir orden (o Abrir otra), Corregir, Cancelar.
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
            $buttons = $this->buttons($draft);
            // El texto nombra el botón real: «Abrir orden» o «Abrir otra».
            $open = array_values($buttons)[0];
            $question = "¿Abrir esta orden?
«{$open}» la deja ABIERTA mientras dura la intervención; se finaliza después, de forma explícita. El informe al cliente solo se envía con la orden finalizada.
Para cambiar algo, escríbeme la corrección o pulsa «Corregir» (si tienes varias propuestas pendientes, usa «Corregir» en esta): se genera una versión nueva.";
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

    /*
     * Nombres de los dos registros (H-08), redactados solo aquí: una
     * propuesta es «Propuesta #X» (todavía no es una orden) y, al abrirse,
     * pasa a ser la «Orden #Y» (work_order_id del borrador; la orden guarda
     * source_reference draft:X).
     */

    /** "Propuesta #12". */
    public function proposalLabel(WorkOrderDraft $draft): string
    {
        return "Propuesta #{$draft->id}";
    }

    /** "Orden #45 (ABC123)". */
    public function orderLabel(\App\Models\WorkOrder $order): string
    {
        $order->loadMissing('vehicle');

        return "Orden #{$order->id} ({$order->vehicle->plate})";
    }

    /** Propuesta abierta: el vínculo propuesta → orden, explícito. */
    public function openedMessage(WorkOrderDraft $draft, \App\Models\WorkOrder $order): string
    {
        return "✅ La {$this->proposalLabel($draft)} abrió la {$this->orderLabel($order)}. Desde ahora es la Orden #{$order->id}: úsala para agregar o cambiar trabajos y para finalizarla.";
    }

    /** Resumen corto para mensajes: "Propuesta #12 (versión 2, placa ABC123)". */
    public function describe(WorkOrderDraft $draft): string
    {
        return $this->proposalLabel($draft) . " (versión {$draft->version}" . (filled($draft->data['plate'] ?? null) ? ", placa {$draft->data['plate']}" : '') . ')';
    }

    /** @return array{action: string, draft_id: int, version: int}|null */
    public static function parseButton(string $replyId): ?array
    {
        if (!preg_match('/^wod:(ok|another|edit|no):(\d+):(\d+)$/', $replyId, $m)) {
            return null;
        }

        return ['action' => $m[1], 'draft_id' => (int) $m[2], 'version' => (int) $m[3]];
    }

    /**
     * Datos que el sistema está pidiendo para un borrador en collecting:
     * la placa si falta (los trabajos no son obligatorios para abrir) y los
     * inválidos. Es lo único que un mensaje posterior puede completar.
     *
     * @return list<string>  claves de campo
     */
    public function requestedFields(WorkOrderDraft $draft, \App\Models\Store $store): array
    {
        $fields = [];
        if (blank($draft->data['plate'] ?? null)) {
            $fields[] = 'plate';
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

        // Nombre y teléfono del cliente son datos relacionados: si se pidió
        // el teléfono, el nombre puede acompañarlo.
        if (in_array('customer_phone', $requested, true)) {
            $requested[] = 'customer_name';
        }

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
            throw new WorkOrderException('not_requested', 'Solo se pueden completar los datos pedidos (' . $this->fieldLabels($requested) . '). No se cambió nada: el mensaje incluía ' . $this->fieldLabels(array_values(array_unique($blocked))) . '. Si es otra orden, se registra como una propuesta nueva.');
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

    /**
     * Qué pasó con una propuesta que ya no está vigente y qué hacer ahora
     * (aprobada → su orden; cancelada; vencida). Solo describe el estado.
     */
    public function closedMessage(WorkOrderDraft $draft): string
    {
        $draft->loadMissing('workOrder.vehicle');

        return match (true) {
            $draft->status === WorkOrderDraft::APPROVED => "La propuesta #{$draft->id} ya se usó para abrir la Orden #{$draft->work_order_id}"
                . ($draft->workOrder?->vehicle ? " ({$draft->workOrder->vehicle->plate})" : '') . '. No se cambió nada: si necesitas cambiar trabajos, pídelo sobre la Orden #' . $draft->work_order_id . '.',
            $draft->status === WorkOrderDraft::REJECTED => "La propuesta #{$draft->id} fue cancelada y no abrió ninguna orden. Si quieres registrar ese trabajo, envía de nuevo la placa y los trabajos y te preparo una propuesta nueva.",
            default => "La propuesta #{$draft->id} venció sin abrirse (las propuestas duran " . WorkOrderDraft::TTL_HOURS . ' horas) y no se registró ninguna orden. Envía de nuevo la placa y los trabajos y te preparo una propuesta nueva.',
        };
    }

    /** @throws WorkOrderException */
    private function assertCurrent(WorkOrderDraft $draft, int $version): void
    {
        if (!$draft->isActive()) {
            throw new WorkOrderException('draft_closed', $this->closedMessage($draft));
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
        // Las propuestas de cambios (kind amend) las decide WorkOrderAmendmentService.
        $own = $draft->kind === WorkOrderDraft::KIND_OPEN
            && $draft->store_id === $actor->store->id
            && $draft->channel === $actor->channel
            && (!$actor->isWhatsapp() || $draft->store_manager_id === $actor->manager?->id);

        if (!$own) {
            throw new WorkOrderException('not_found', 'Propuesta no encontrada.');
        }
    }

    /** Propuestas activas de ESTE actor (taller, canal, mecánico/usuario). */
    private function activeQuery(WorkOrderActor $actor): \Illuminate\Database\Eloquent\Builder
    {
        $this->expireStale($actor);

        return WorkOrderDraft::withoutGlobalScope('store')
            ->where('store_id', $actor->store->id)
            ->where('channel', $actor->channel)
            ->where('store_manager_id', $actor->manager?->id)
            ->where('user_id', $actor->user?->id)
            ->opening()
            ->active();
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
