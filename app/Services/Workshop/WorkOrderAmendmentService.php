<?php

namespace App\Services\Workshop;

use App\Models\WhatsAppMessage;
use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;
use App\Services\Conversations\ConversationContext;
use App\Services\WhatsAppService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cambios conversacionales sobre órdenes ABIERTAS (etapa 3), con la misma
 * mecánica de propuesta que la apertura: nada se guarda porque la IA haya
 * interpretado un mensaje. Se guarda en work_order_drafts (kind amend):
 *
 * - propose(): la IA envía los cambios en lenguaje estructurado. El backend
 *   resuelve la orden DENTRO del taller del actor. Con varias abiertas de
 *   la placa no elige ninguna: la propuesta queda en collecting y se envía
 *   la lista (wou:s). Con una, arma la vista previa sobre su revisión vigente.
 * - La vista previa la genera el backend: la orden COMPLETA tal como
 *   quedaría, con lo que cambia marcado y las observaciones completas
 *   (anteriores y nuevas). Botones: Guardar cambios / Corregir / Descartar.
 * - Las posiciones de trabajos se refieren a la revisión mostrada; al armar
 *   la propuesta se fija la huella de cada trabajo tocado y de las
 *   observaciones (WorkOrderService::itemFingerprint / notesFingerprint).
 * - confirm(): solo el gestor que la propuso, con la versión vigente de la
 *   propuesta, dentro de los 30 minutos y una sola vez. Vuelve a validar en
 *   backend taller, estado abierta, revisión y huellas (amend), y que el
 *   resultado sea EXACTAMENTE el mostrado (observaciones incluidas: se
 *   guarda el texto de la propuesta, la IA no lo vuelve a generar). Si la
 *   orden cambió o se finalizó, la propuesta queda stale y se pide una
 *   vista previa nueva.
 * - Una nueva propuesta del mismo gestor para la misma orden reemplaza la
 *   anterior (nueva versión: los botones viejos dejan de servir). Gestores
 *   distintos tienen propuestas independientes: gana la primera que se
 *   confirma; la otra queda desactualizada.
 * - Nunca cambia la placa ni el teléfono del cliente.
 */
class WorkOrderAmendmentService
{
    public const BUTTON_PREFIX = 'wou:';
    public const ACTION_SAVE = 'y';
    public const ACTION_CORRECT = 'e';
    public const ACTION_DISCARD = 'n';
    public const ACTION_SELECT = 's';

    /** Operaciones que acepta la IA (append_notes se convierte en set_notes con el texto exacto). */
    public const OPERATIONS = ['add_item', 'edit_item', 'remove_item', 'set_mileage', 'set_notes', 'append_notes', 'set_next_service'];

    /** Límite de un mensaje de texto de WhatsApp (la vista previa se parte por líneas). */
    public const MAX_TEXT = 4000;

    public function __construct(
        private readonly WorkOrderService $orders,
        private readonly WorkshopQueryService $queries,
    ) {}

    /**
     * Prepara una propuesta de cambios. Devuelve la propuesta y, si hay que
     * elegir la orden, las órdenes abiertas candidatas (choice).
     *
     * - Si el gestor pulsó «Corregir» en una propuesta de cambios, esta
     *   llamada la reemplaza (misma orden; no hace falta volver a elegir).
     * - Si no: orden por número o placa dentro del taller. 0 abiertas →
     *   no_open_order; varias → choice (nunca se elige sola, aunque se
     *   indique un número); una → vista previa.
     *
     * @return array{draft: WorkOrderDraft, changed: bool, choice: ?Collection}
     *
     * @throws WorkOrderException
     */
    public function propose(WorkOrderActor $actor, ?int $orderId, ?string $plate, array $changes): array
    {
        $operations = $this->normalizeChanges($changes);

        $order = $orderId ? $this->queries->order($actor->store, $orderId) : null;
        $plate = $order?->vehicle->plate ?? (filled($plate) ? \App\Models\Vehicle::normalizePlate($plate) : null);

        if ($order) {
            $this->orders->assertOpen($order);
        }

        // Corrección pedida con el botón: la propuesta en corrección es el destino.
        $correcting = $this->activeQuery($actor)->where('status', WorkOrderDraft::CORRECTING)->latest('id')->first();
        if ($correcting && ($order === null || $order->id === $correcting->work_order_id) && ($plate === null || $plate === ($correcting->data['plate'] ?? null))) {
            return $this->bind($actor, $correcting->id, $this->targetOrder($actor, $correcting->work_order_id), $operations);
        }

        if (blank($plate)) {
            throw new WorkOrderException('order_required', 'Indica el número de orden o la placa.');
        }

        $open = $this->queries->openOrders($actor->store, $plate);

        if ($open->isEmpty()) {
            throw new WorkOrderException('no_open_order', "No hay ninguna orden abierta de {$plate} en este taller (una orden finalizada no admite cambios).");
        }

        if ($open->count() > 1) {
            return ['draft' => $this->awaitChoice($actor, $plate, $operations), 'changed' => true, 'choice' => $open];
        }

        $existing = $this->activeQuery($actor)->where('work_order_id', $open->first()->id)->latest('id')->first();

        return $this->bind($actor, $existing?->id, $open->first(), $operations);
    }

    /**
     * El gestor eligió la orden en la lista (wou:s): se valida en backend que
     * sea del taller, esté abierta y tenga la placa de la propuesta.
     *
     * @return array{draft: WorkOrderDraft, changed: bool, choice: null}
     *
     * @throws WorkOrderException
     */
    public function select(WorkOrderDraft $draft, int $version, int $orderId, WorkOrderActor $actor): array
    {
        return DB::transaction(function () use ($draft, $version, $orderId, $actor) {
            $draft = $this->locked($draft->id, $actor, fn ($d) => $this->assertCurrent($d, $version));

            if ($draft->status !== WorkOrderDraft::COLLECTING) {
                throw new WorkOrderException('draft_closed', 'Esa lista ya no está vigente.');
            }

            $order = $this->queries->order($actor->store, $orderId);

            if ($order->vehicle->plate !== ($draft->data['plate'] ?? null)) {
                throw new WorkOrderException('not_found', 'Orden no encontrada.');
            }

            $this->orders->assertOpen($order);

            return $this->bind($actor, $draft->id, $order, $draft->data['operations']);
        });
    }

    /** @throws WorkOrderException */
    public function startCorrection(WorkOrderDraft $draft, int $version, WorkOrderActor $actor): WorkOrderDraft
    {
        return DB::transaction(function () use ($draft, $version, $actor) {
            $draft = $this->locked($draft->id, $actor, fn ($d) => $this->assertCurrent($d, $version));

            if ($draft->status === WorkOrderDraft::PROPOSED) {
                $draft->forceFill(['status' => WorkOrderDraft::CORRECTING])->save();

                // Una sola propuesta de cambios en corrección por gestor.
                $this->activeQuery($actor)->where('status', WorkOrderDraft::CORRECTING)->whereKeyNot($draft->id)
                    ->update(['status' => WorkOrderDraft::PROPOSED, 'updated_at' => now()]);
            } elseif ($draft->status !== WorkOrderDraft::CORRECTING) {
                throw new WorkOrderException('draft_closed', 'Esa propuesta todavía espera que elijas la orden.');
            }

            return $draft;
        });
    }

    /**
     * Guarda la versión $version de la propuesta. Idempotente: una segunda
     * confirmación devuelve la orden sin volver a aplicar nada (applied false).
     *
     * @return array{order: WorkOrder, applied: bool, draft: WorkOrderDraft}
     *
     * @throws WorkOrderException
     */
    public function confirm(WorkOrderDraft $draft, int $version, WorkOrderActor $actor): array
    {
        // Solo un rechazo de la ORDEN (cambió o se finalizó) invalida la
        // propuesta; un botón de una versión anterior no toca la vigente.
        $orderChecked = false;

        try {
            return DB::transaction(function () use ($draft, $version, $actor, &$orderChecked) {
                $draft = $this->locked($draft->id, $actor);

                if ($draft->status === WorkOrderDraft::APPROVED) {
                    return ['order' => $this->targetOrder($actor, $draft->work_order_id), 'applied' => false, 'draft' => $draft];
                }

                $this->assertCurrent($draft, $version);

                if (!in_array($draft->status, [WorkOrderDraft::PROPOSED, WorkOrderDraft::CORRECTING], true)) {
                    throw new WorkOrderException('order_required', 'Primero elige la orden en la lista.');
                }

                $orderChecked = true;
                $order = $this->orders->amend($this->targetOrder($actor, $draft->work_order_id), $actor, (int) $draft->base_revision, $draft->data['operations']);

                // Se guarda exactamente lo que se mostró (o nada).
                if (WorkOrderService::amendableSnapshot($this->orders->currentData($order)) !== WorkOrderService::amendableSnapshot($draft->data['result'])) {
                    throw new WorkOrderException('stale_version', "La orden #{$order->id} no quedaría como en la vista previa: revisa la versión vigente.");
                }

                $draft->forceFill(['status' => WorkOrderDraft::APPROVED, 'decided_at' => now()])->save();

                return ['order' => $order, 'applied' => true, 'draft' => $draft];
            });
        } catch (WorkOrderException $e) {
            // La orden cambió o se finalizó: esta vista previa no vuelve a servir.
            if ($orderChecked && in_array($e->errorCode, ['stale_version', 'order_finalized', 'not_found'], true)) {
                WorkOrderDraft::withoutGlobalScope('store')->whereKey($draft->id)->amendments()->whereIn('status', WorkOrderDraft::ACTIVE)
                    ->update(['status' => WorkOrderDraft::STALE, 'decided_at' => now(), 'updated_at' => now()]);
            }

            throw $e;
        }
    }

    /** @throws WorkOrderException */
    public function discard(WorkOrderDraft $draft, WorkOrderActor $actor): WorkOrderDraft
    {
        return DB::transaction(function () use ($draft, $actor) {
            $draft = $this->locked($draft->id, $actor);

            if ($draft->status === WorkOrderDraft::APPROVED) {
                throw new WorkOrderException('already_applied', 'Esos cambios ya se guardaron.');
            }

            if ($draft->isActive()) {
                $draft->forceFill(['status' => WorkOrderDraft::REJECTED, 'decided_at' => now()])->save();
            }

            return $draft;
        });
    }

    /**
     * Propuestas de cambios activas de ESTE gestor, más recientes primero.
     *
     * @return EloquentCollection<int, WorkOrderDraft>
     */
    public function activeListFor(WorkOrderActor $actor): EloquentCollection
    {
        return $this->activeQuery($actor)->latest('id')->limit(WorkOrderDraftService::MAX_LISTED)->get();
    }

    /** Propuesta de cambios activa de ESTE gestor con ese id. */
    public function activeById(WorkOrderActor $actor, int $id): ?WorkOrderDraft
    {
        return $this->activeQuery($actor)->whereKey($id)->first();
    }

    /** Cambios en lenguaje simple (para el estado de la IA), sin huellas. */
    public function describeOperations(WorkOrderDraft $draft): array
    {
        return array_map(fn ($op) => array_diff_key($op, ['expected' => true]), $draft->data['operations'] ?? []);
    }

    // ── Vista previa y mensajes ──────────────────────────────────────────

    /** Vista previa completa generada por el backend a partir de lo guardado en la propuesta. */
    public function previewText(WorkOrderDraft $draft): string
    {
        $order = WorkOrder::withoutGlobalScope('store')->with(['vehicle'])->findOrFail($draft->work_order_id);
        $before = $draft->data['before'];
        $after = $draft->data['result'];
        $operations = $draft->data['operations'];

        $lines = ["📝 *Cambios propuestos a la orden #{$order->id}* ({$order->vehicle->plate})", "Propuesta {$draft->id}, versión {$draft->version}, sobre la revisión {$draft->base_revision} de la orden.", 'Así quedará la orden (sigue ABIERTA):'];
        $lines[] = 'Fecha: ' . $after['service_date'];
        $lines[] = 'Kilometraje: ' . $this->km($after['mileage']) . $this->was($before['mileage'] !== $after['mileage'], $this->km($before['mileage']));
        $lines[] = 'Trabajos:';

        $edited = collect($operations)->where('op', 'edit_item')->pluck('position')->all();
        $removed = collect($operations)->where('op', 'remove_item')->pluck('position')->all();
        $kept = 0;
        foreach ($before['services'] as $index => $item) {
            if (in_array($index + 1, $removed, true)) {
                continue;
            }
            $new = $after['services'][$kept++];
            $lines[] = "{$kept}. " . $this->item($new) . (in_array($index + 1, $edited, true) ? ' ✏️ (antes: ' . $this->item($item) . ')' : '');
        }
        foreach (array_slice($after['services'], $kept) as $item) {
            $lines[] = (++$kept) . '. ' . $this->item($item) . ' ➕ nuevo';
        }
        if ($after['services'] === []) {
            $lines[] = '—';
        }
        foreach ($removed as $position) {
            $lines[] = '🗑️ Se elimina: ' . $this->item($before['services'][$position - 1]);
        }

        $total = collect($after['services'])->whereNotNull('cost')->sum('cost');
        $lines[] = 'Total: ' . (collect($after['services'])->whereNotNull('cost')->isNotEmpty() ? $this->money($total) : '—');
        $lines[] = 'Cliente: ' . ($order->customer_name ?? '—') . ' / ' . ($order->customer_phone ?? 'sin teléfono') . ' (no cambia)';

        if (($before['notes'] ?? null) !== ($after['notes'] ?? null)) {
            $lines[] = 'Observaciones ✏️ — texto completo que quedará guardado:';
            $lines[] = $after['notes'] !== null ? "«{$after['notes']}»" : '(sin observaciones: se borran)';
            $lines[] = 'Reemplaza a:';
            $lines[] = $before['notes'] !== null ? "«{$before['notes']}»" : '(no había observaciones)';
        } else {
            $lines[] = 'Observaciones: ' . ($after['notes'] ?? '—');
        }

        $next = $this->nextService($after);
        $lines[] = 'Próximo mantenimiento: ' . $next . $this->was($next !== $this->nextService($before), $this->nextService($before));

        return implode("\n", $lines);
    }

    /**
     * Envía la vista previa vigente y, solo si llegó completa, los botones.
     * Devuelve true si llegaron los botones.
     */
    public function sendPreview(WorkOrderDraft $draft, string $phone): bool
    {
        $id = fn (string $action) => self::BUTTON_PREFIX . "{$action}:{$draft->id}:{$draft->version}";
        $question = "¿Guardar estos cambios en la orden #{$draft->work_order_id}?\n«Corregir» te pedirá cómo deben quedar los cambios y generará una vista previa nueva. «Descartar» no cambia nada. Esta vista previa vence en " . WorkOrderDraft::AMEND_TTL_MINUTES . ' minutos.';
        $buttons = [$id(self::ACTION_SAVE) => 'Guardar cambios', $id(self::ACTION_CORRECT) => 'Corregir', $id(self::ACTION_DISCARD) => 'Descartar'];

        return $this->sendWithButtons($draft, $phone, $this->previewText($draft), $question, $buttons);
    }

    /** Lista para elegir la orden (varias abiertas de la placa): nunca se elige sola. */
    public function sendChoice(WorkOrderDraft $draft, Collection $open, string $phone): bool
    {
        $shown = $open->take(WhatsAppService::MAX_LIST_ROWS);
        $rows = [];

        foreach ($shown as $order) {
            $opened = $order->created_at->setTimezone($order->store->localTimezone())->format('d/m') . ($order->createdByManager ? " {$order->createdByManager->name}" : '');
            $rows[self::BUTTON_PREFIX . self::ACTION_SELECT . ":{$draft->id}:{$draft->version}:{$order->id}"] = "#{$order->id} · {$opened} · " . ($order->items->last()?->description ?? 'sin trabajos');
        }

        $body = "Hay {$open->count()} órdenes abiertas de {$draft->data['plate']}. ¿A cuál le aplico los cambios? Después te mostraré la vista previa para confirmar."
            . ($open->count() > $shown->count() ? " Se muestran las {$shown->count()} más antiguas." : '');
        $message = $this->save($draft->store_id, $phone, $body);

        return WhatsAppService::sendList($phone, $body, 'Elegir orden', $rows, $message->id);
    }

    /** Contenido vigente de la orden generado por el backend (tras guardar o si la vista previa quedó vieja). */
    public function orderText(WorkOrder $order): string
    {
        $order->loadMissing(['vehicle', 'items']);
        $data = $this->orders->currentData($order);

        $lines = ["Orden #{$order->id} ({$order->vehicle->plate}) · " . (WorkOrder::STATUSES[$order->status] ?? $order->status) . " · revisión {$order->revision}"];
        $lines[] = 'Fecha: ' . $data['service_date'];
        $lines[] = 'Kilometraje: ' . $this->km($data['mileage']);
        $lines[] = 'Trabajos:';
        foreach ($data['services'] as $index => $item) {
            $lines[] = ($index + 1) . '. ' . $this->item($item);
        }
        if ($data['services'] === []) {
            $lines[] = '—';
        }
        $lines[] = 'Total: ' . (($total = $order->total()) !== null ? $this->money($total) : '—');
        $lines[] = 'Observaciones: ' . ($data['notes'] ?? '—');
        $lines[] = 'Próximo mantenimiento: ' . $this->nextService($data);

        return implode("\n", $lines);
    }

    /** Envía un texto largo partido por líneas en mensajes de texto. Devuelve false si alguno falla. */
    public function sendText(int $storeId, string $phone, string $text): bool
    {
        foreach ($this->chunks($text) as $chunk) {
            $message = $this->save($storeId, $phone, $chunk);

            if (!WhatsAppService::sendMessage($phone, $chunk, $message->id)) {
                $message->update(['delivery_status' => 'failed']);

                return false;
            }
        }

        return true;
    }

    /** @return array{action: string, draft_id: int, version: int, order_id: ?int}|null */
    public static function parseButton(string $replyId): ?array
    {
        if (preg_match('/^wou:(y|e|n):(\d+):(\d+)$/', $replyId, $m)) {
            return ['action' => $m[1], 'draft_id' => (int) $m[2], 'version' => (int) $m[3], 'order_id' => null];
        }

        if (preg_match('/^wou:s:(\d+):(\d+):(\d+)$/', $replyId, $m)) {
            return ['action' => self::ACTION_SELECT, 'draft_id' => (int) $m[1], 'version' => (int) $m[2], 'order_id' => (int) $m[3]];
        }

        return null;
    }

    // ── Internos ─────────────────────────────────────────────────────────

    /**
     * Valida la forma de los cambios que propone la IA (sin huellas: las
     * fija el backend al armar la vista previa sobre la orden).
     *
     * @throws WorkOrderException
     */
    private function normalizeChanges(array $changes): array
    {
        $operations = [];
        $invalid = fn (string $why) => new WorkOrderException('invalid_operation', $why);

        foreach (array_values($changes) as $change) {
            if (!is_array($change) || !in_array($change['op'] ?? null, self::OPERATIONS, true)) {
                throw $invalid('Cambio no permitido: solo trabajos, kilometraje, observaciones y próximo mantenimiento (la placa y el teléfono no se cambian aquí).');
            }

            $keys = match ($change['op']) {
                'add_item' => ['description', 'cost'],
                'edit_item' => ['position', 'description', 'cost'],
                'remove_item' => ['position'],
                'set_mileage' => ['mileage'],
                'set_notes', 'append_notes' => ['notes'],
                'set_next_service' => ['date', 'mileage'],
            };

            $operations[] = ['op' => $change['op'], ...array_intersect_key($change, array_flip($keys))];
        }

        if ($operations === []) {
            throw $invalid('No se indicó ningún cambio.');
        }

        if (collect($operations)->whereIn('op', ['set_notes', 'append_notes'])->count() > 1) {
            throw $invalid('Indica un solo cambio de observaciones (el texto completo o lo que se agrega).');
        }

        return $operations;
    }

    /**
     * Fija la orden, la revisión base y las huellas; calcula el resultado
     * (validado) y guarda la nueva versión de la propuesta.
     *
     * @return array{draft: WorkOrderDraft, changed: bool, choice: null}
     *
     * @throws WorkOrderException
     */
    private function bind(WorkOrderActor $actor, ?int $draftId, WorkOrder $order, array $operations): array
    {
        return DB::transaction(function () use ($actor, $draftId, $order, $operations) {
            $draft = $draftId
                ? $this->locked($draftId, $actor)
                : new WorkOrderDraft(['store_id' => $actor->store->id, 'store_manager_id' => $actor->manager?->id, 'user_id' => $actor->user?->id, 'channel' => $actor->channel, 'kind' => WorkOrderDraft::KIND_AMEND, 'version' => 0]);

            $order = WorkOrder::withoutGlobalScope('store')->with(['items', 'vehicle', 'store'])->findOrFail($order->id);
            $before = $this->orders->currentData($order);
            $bound = $this->withFingerprints($before, $operations);
            $result = $this->orders->previewAmendment($order, $actor, $bound);

            if (WorkOrderService::amendableSnapshot($result) === WorkOrderService::amendableSnapshot($before)) {
                throw new WorkOrderException('no_changes', "Esos cambios no modifican la orden #{$order->id}: ya está así.");
            }

            // before: lo mostrado como "antes" (revisión base); result: lo que se guardará.
            $data = ['plate' => $order->vehicle->plate, 'operations' => $bound, 'before' => $before, 'result' => $result];
            $hash = hash('sha256', json_encode([$order->id, $order->revision, $data]));

            // Reproceso del mismo mensaje con el mismo contenido: sin versión nueva.
            if ($draft->exists && $draft->data_hash === $hash && $draft->status === WorkOrderDraft::PROPOSED) {
                return ['draft' => $draft, 'changed' => false, 'choice' => null];
            }

            $draft->fill([
                'work_order_id' => $order->id,
                'base_revision' => $order->revision,
                'data' => $data,
                'data_hash' => $hash,
                'status' => WorkOrderDraft::PROPOSED,
                'last_source_reference' => $actor->reference,
                'expires_at' => now()->addMinutes(WorkOrderDraft::AMEND_TTL_MINUTES),
            ]);
            $draft->version++;
            $draft->save();

            return ['draft' => $draft, 'changed' => true, 'choice' => null];
        });
    }

    /** Propuesta en espera de que el gestor elija la orden. */
    private function awaitChoice(WorkOrderActor $actor, string $plate, array $operations): WorkOrderDraft
    {
        $draft = new WorkOrderDraft([
            'store_id' => $actor->store->id,
            'store_manager_id' => $actor->manager?->id,
            'user_id' => $actor->user?->id,
            'channel' => $actor->channel,
            'kind' => WorkOrderDraft::KIND_AMEND,
            'version' => 1,
            'status' => WorkOrderDraft::COLLECTING,
            'data' => ['plate' => $plate, 'operations' => $operations],
            'data_hash' => hash('sha256', json_encode([$plate, $operations])),
            'last_source_reference' => $actor->reference,
            'expires_at' => now()->addMinutes(WorkOrderDraft::AMEND_TTL_MINUTES),
        ]);
        $draft->save();

        return $draft;
    }

    /**
     * Agrega las huellas de lo mostrado y convierte append_notes en
     * set_notes con el texto completo exacto (anterior + salto + agregado).
     *
     * @throws WorkOrderException
     */
    private function withFingerprints(array $before, array $operations): array
    {
        return array_map(function (array $op) use ($before) {
            if (in_array($op['op'], ['edit_item', 'remove_item'], true)) {
                $position = filter_var($op['position'] ?? null, FILTER_VALIDATE_INT);

                if ($position === false || !isset($before['services'][$position - 1])) {
                    throw new WorkOrderException('invalid_operation', 'No existe el trabajo ' . ($op['position'] ?? '?') . ' en la orden: consulta sus trabajos vigentes.');
                }

                return [...$op, 'position' => $position, 'expected' => WorkOrderService::itemFingerprint($before['services'][$position - 1])];
            }

            if ($op['op'] === 'append_notes') {
                $added = trim((string) ($op['notes'] ?? ''));

                if ($added === '') {
                    throw new WorkOrderException('invalid_operation', 'Indica el texto que se agrega a las observaciones.');
                }

                return ['op' => 'set_notes', 'notes' => filled($before['notes']) ? $before['notes'] . "\n" . $added : $added, 'expected' => WorkOrderService::notesFingerprint($before['notes'])];
            }

            if ($op['op'] === 'set_notes') {
                return [...$op, 'expected' => WorkOrderService::notesFingerprint($before['notes'])];
            }

            return $op;
        }, $operations);
    }

    /** @throws WorkOrderException */
    private function targetOrder(WorkOrderActor $actor, ?int $orderId): WorkOrder
    {
        return $this->queries->order($actor->store, (int) $orderId);
    }

    /**
     * Propuesta de cambios bloqueada, de ESTE gestor (mismo taller, canal y remitente).
     *
     * @throws WorkOrderException
     */
    private function locked(int $draftId, WorkOrderActor $actor, ?\Closure $check = null): WorkOrderDraft
    {
        $draft = WorkOrderDraft::withoutGlobalScope('store')->amendments()->lockForUpdate()->find($draftId)
            ?? throw new WorkOrderException('not_found', 'Propuesta no encontrada.');

        $own = $draft->store_id === $actor->store->id
            && $draft->channel === $actor->channel
            && $draft->store_manager_id === $actor->manager?->id
            && $draft->user_id === $actor->user?->id;

        if (!$own) {
            throw new WorkOrderException('not_found', 'Propuesta no encontrada.');
        }

        if ($check) {
            $check($draft);
        }

        return $draft;
    }

    /** @throws WorkOrderException */
    private function assertCurrent(WorkOrderDraft $draft, int $version): void
    {
        if ($draft->status === WorkOrderDraft::STALE) {
            throw new WorkOrderException('stale_version', 'Esa vista previa quedó desactualizada porque la orden cambió: pide los cambios de nuevo para generar una vista previa nueva.');
        }

        if (!$draft->isActive()) {
            throw new WorkOrderException('draft_closed', 'Esa propuesta de cambios ya se guardó, se descartó o venció (dura ' . WorkOrderDraft::AMEND_TTL_MINUTES . ' minutos). No se cambió nada.');
        }

        if ($version !== $draft->version) {
            throw new WorkOrderException('stale_version', 'Esa vista previa ya no es la vigente (la propuesta cambió): revisa la versión más reciente.');
        }
    }

    private function activeQuery(WorkOrderActor $actor): \Illuminate\Database\Eloquent\Builder
    {
        WorkOrderDraft::withoutGlobalScope('store')->where('store_id', $actor->store->id)->amendments()
            ->whereIn('status', WorkOrderDraft::ACTIVE)->where('expires_at', '<=', now())
            ->update(['status' => WorkOrderDraft::EXPIRED, 'updated_at' => now()]);

        return WorkOrderDraft::withoutGlobalScope('store')
            ->where('store_id', $actor->store->id)
            ->where('channel', $actor->channel)
            ->where('store_manager_id', $actor->manager?->id)
            ->where('user_id', $actor->user?->id)
            ->amendments()
            ->active();
    }

    private function sendWithButtons(WorkOrderDraft $draft, string $phone, string $preview, string $question, array $buttons): bool
    {
        $body = $preview . "\n\n" . $question;

        if (mb_strlen($body) > WhatsAppService::MAX_INTERACTIVE_BODY) {
            if (!$this->sendText($draft->store_id, $phone, $preview)) {
                return $this->failed($draft, 'text');
            }

            $body = $question;
        }

        $message = $this->save($draft->store_id, $phone, $body);

        if (WhatsAppService::sendButtons($phone, $body, $buttons, $message->id)) {
            return true;
        }

        $message->update(['delivery_status' => 'failed']);

        return $this->failed($draft, 'buttons');
    }

    private function failed(WorkOrderDraft $draft, string $part): bool
    {
        Log::warning('WORK_ORDER_AMENDMENT_PREVIEW_NOT_DELIVERED', ['draft_id' => $draft->id, 'version' => $draft->version, 'part' => $part]);

        return false;
    }

    /** @return list<string> */
    private function chunks(string $text): array
    {
        $chunks = [];
        $current = '';

        foreach (explode("\n", $text) as $line) {
            // Una línea más larga que un mensaje (no ocurre con los límites actuales) se corta.
            foreach (mb_str_split($line, self::MAX_TEXT) ?: [''] as $piece) {
                $candidate = $current === '' ? $piece : $current . "\n" . $piece;

                if (mb_strlen($candidate) > self::MAX_TEXT) {
                    $chunks[] = $current;
                    $candidate = $piece;
                }

                $current = $candidate;
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    private function save(int $storeId, string $phone, string $content): WhatsAppMessage
    {
        return WhatsAppMessage::create([...ConversationContext::workshop($storeId)->attributes(), 'customer_phone' => $phone, 'role' => 'assistant', 'content' => $content]);
    }

    private function item(array $item): string
    {
        return $item['description'] . ($item['cost'] !== null ? ': ' . $this->money($item['cost']) : '');
    }

    private function money(mixed $value): string
    {
        return '$' . number_format((float) $value, 0, ',', '.');
    }

    private function km(?int $value): string
    {
        return $value !== null ? number_format($value, 0, ',', '.') . ' km' : '—';
    }

    private function nextService(array $data): string
    {
        $next = array_filter([$data['next_service_date'] ?? null, isset($data['next_service_mileage']) ? $this->km((int) $data['next_service_mileage']) : null]);

        return $next ? implode(' o ', $next) : '—';
    }

    private function was(bool $changed, string $before): string
    {
        return $changed ? " ✏️ (antes: {$before})" : '';
    }
}
