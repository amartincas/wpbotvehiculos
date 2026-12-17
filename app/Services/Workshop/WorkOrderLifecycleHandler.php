<?php

namespace App\Services\Workshop;

use App\Models\StoreManager;
use App\Models\WhatsAppMessage;
use App\Models\WorkOrder;
use App\Services\Conversations\ConversationContext;
use App\Services\Identity\IdentityService;
use App\Services\WhatsAppService;
use App\Support\Phone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Finalización explícita de órdenes abiertas por WhatsApp, atendida SIN IA:
 *   wof:{s|y|n}:{orden}:{revisión}
 * - s: el gestor eligió una orden de la lista (varias abiertas de la misma
 *   placa): solo se le muestra la confirmación de ESA orden;
 * - y: «Finalizar» la revisión mostrada (WorkOrderService::finalize);
 * - n: «Seguir editando» (no cambia nada).
 *
 * La IA solo pide la oferta (offer): nunca elige entre varias órdenes
 * abiertas ni finaliza. Con varias abiertas para la placa se envía SIEMPRE
 * la lista, aunque la IA haya indicado un número. Al pulsar, el backend
 * vuelve a autorizar a quien pulsa como gestor activo del taller de la
 * orden (cualquier gestor del taller, no solo quien la abrió) y vuelve a
 * validar estado y revisión.
 */
class WorkOrderLifecycleHandler
{
    public const PREFIX = 'wof:';

    private const PATTERN = '/^wof:(s|y|n):(\d+):(\d+)$/';

    public function __construct(
        private readonly IdentityService $identity,
        private readonly WorkOrderService $orders,
        private readonly WorkshopQueryService $queries,
        private readonly WorkOrderReportService $reports,
    ) {}

    public static function handles(?string $replyId): bool
    {
        return $replyId !== null && str_starts_with($replyId, self::PREFIX);
    }

    /**
     * Ofrece finalizar: resuelve la orden por número o placa dentro del
     * taller del actor. 0 abiertas → error; 1 → confirmación; varias →
     * lista para elegir. Devuelve [status, message] para la herramienta.
     *
     * @return array{status: string, message: string, orders?: list<array>}
     *
     * @throws WorkOrderException
     */
    public function offer(WorkOrderActor $actor, ?int $orderId, ?string $plate, string $phone): array
    {
        if ($orderId) {
            $order = $this->queries->order($actor->store, $orderId);
            $this->orders->assertOpen($order);
            $plate = $order->vehicle->plate;
        }

        if (blank($plate)) {
            throw new WorkOrderException('order_required', 'Indica el número de orden o la placa.');
        }

        $open = $this->queries->openOrders($actor->store, $plate);

        if ($open->isEmpty()) {
            throw new WorkOrderException('no_open_order', "No hay ninguna orden abierta de {$plate} en este taller.");
        }

        if ($open->count() > 1) {
            $this->sendChoice($open, $phone);

            return [
                'status' => 'choice_sent',
                'message' => "Hay {$open->count()} órdenes abiertas de {$plate}: se envió la lista para que el mecánico elija cuál finalizar. No elijas tú ni digas que se finalizó.",
                'orders' => $open->map(fn (WorkOrder $o) => ['order_id' => $o->id, 'opened_at' => $o->created_at?->format('Y-m-d H:i'), 'items' => $o->items->count()])->all(),
            ];
        }

        $order = $open->first();

        if ($order->items->isEmpty()) {
            throw new WorkOrderException('no_items', "La orden #{$order->id} no tiene trabajos: debe tener al menos uno para finalizarla.");
        }

        $this->sendConfirmation($order, $phone);

        return ['status' => 'confirmation_sent', 'order_id' => $order->id, 'message' => "Se envió al mecánico el resumen de la orden #{$order->id} con el botón «Finalizar». NO está finalizada hasta que lo pulse."];
    }

    public function handle(string $from, string $replyId, ?string $wamid): void
    {
        $button = preg_match(self::PATTERN, $replyId, $m) ? ['action' => $m[1], 'order_id' => (int) $m[2], 'revision' => (int) $m[3]] : null;
        $order = $button ? WorkOrder::withoutGlobalScope('store')->find($button['order_id']) : null;
        $context = $order ? $this->identity->authorizeContext($this->identity->resolve($from), "store:{$order->store_id}") : null;
        $manager = $context ? StoreManager::with('store')->where('store_id', $order->store_id)->where('phone', Phone::normalize($from))->where('is_active', true)->first() : null;

        if (!$manager) {
            Log::warning('WORKSHOP_LIFECYCLE_BUTTON_REJECTED', ['message_id' => $wamid, 'reason' => $button ? 'not_authorized' : 'malformed']);
            WhatsAppService::sendMessage($from, 'Esa opción ya no está disponible para tu número.');

            return;
        }

        $this->save($context, $from, 'user', '[Botón] ' . match ($button['action']) {
            's' => "Orden #{$order->id}",
            'y' => 'Finalizar',
            default => 'Seguir editando',
        });

        $actor = WorkOrderActor::whatsapp($manager, $wamid);

        if ($button['action'] === 'n') {
            $this->reply($context, $from, "La orden #{$order->id} sigue abierta.");

            return;
        }

        if ($button['action'] === 's') {
            if (!$order->isOpen()) {
                $this->reply($context, $from, "La orden #{$order->id} ya está finalizada.");

                return;
            }

            $order->load(['vehicle', 'items', 'createdByManager']);

            if ($order->items->isEmpty()) {
                $this->reply($context, $from, "La orden #{$order->id} no tiene trabajos: debe tener al menos uno para finalizarla.");

                return;
            }

            $this->sendConfirmation($order, $from);

            return;
        }

        try {
            $result = $this->orders->finalize($order, $actor, $button['revision']);
        } catch (WorkOrderException $e) {
            $this->reply($context, $from, $e->getMessage());

            // Resumen viejo: se muestra el vigente para confirmar sobre él.
            if ($e->errorCode === 'stale_version' && ($fresh = $order->fresh(['vehicle', 'items', 'createdByManager']))->isOpen() && $fresh->items->isNotEmpty()) {
                $this->sendConfirmation($fresh, $from);
            }

            return;
        }

        Log::info('WORKSHOP_ORDER_FINALIZED', ['message_id' => $wamid, 'order_id' => $order->id, 'already' => $result->alreadyFinalized]);

        if ($result->alreadyFinalized) {
            $this->reply($context, $from, "La orden #{$order->id} ya estaba finalizada. No se cambió nada.");

            return;
        }

        $finalized = $result->order;
        $this->reply($context, $from, "✅ Orden #{$finalized->id} ({$finalized->vehicle->plate}) finalizada. Ya no admite cambios. El informe NO se envió automáticamente.");

        // Finalizar no envía: se ofrece la acción explícita que corresponda.
        if (!$finalized->customer_phone) {
            $this->reply($context, $from, 'La orden no tiene teléfono del cliente: puedes agregarlo para enviar el informe.');
        } elseif ($this->reports->isAuthorized($finalized)) {
            app(WorkshopReportHandler::class)->sendPrompt($finalized, $from);
        } else {
            app(WorkshopButtonHandler::class)->sendAuthorizationPrompt($finalized, $from);
        }
    }

    /** Resumen generado por el backend con «Finalizar» / «Seguir editando» para la revisión vigente. */
    public function sendConfirmation(WorkOrder $order, string $phone): bool
    {
        $order->loadMissing(['vehicle', 'items', 'createdByManager']);
        $money = fn ($v) => '$' . number_format((float) $v, 0, ',', '.');

        $lines = ["¿Finalizar la orden #{$order->id} ({$order->vehicle->plate})?", $this->opened($order), 'Trabajos:'];
        foreach ($order->items as $item) {
            $lines[] = "{$item->position}. {$item->description}" . ($item->cost !== null ? ': ' . $money($item->cost) : '');
        }
        $lines[] = 'Total: ' . (($total = $order->total()) !== null ? $money($total) : '—');
        $lines[] = 'Una orden finalizada ya no admite cambios. El informe no se envía automáticamente.';

        $body = implode("\n", $lines);
        $message = $this->save(ConversationContext::workshop($order->store_id), $phone, 'assistant', $body);

        return WhatsAppService::sendButtons($phone, $body, [
            self::PREFIX . "y:{$order->id}:{$order->revision}" => 'Finalizar',
            self::PREFIX . "n:{$order->id}:{$order->revision}" => 'Seguir editando',
        ], $message->id);
    }

    /** Lista para elegir entre varias órdenes abiertas de la misma placa (nunca se elige sola). */
    private function sendChoice(Collection $open, string $phone): void
    {
        $first = $open->first();
        $shown = $open->take(WhatsAppService::MAX_LIST_ROWS);
        $rows = [];

        foreach ($shown as $order) {
            $last = $order->items->last()?->description ?? 'sin trabajos';
            $rows[self::PREFIX . "s:{$order->id}:{$order->revision}"] = "#{$order->id} · {$this->openedShort($order)} · {$last}";
        }

        $body = "Hay {$open->count()} órdenes abiertas de {$first->vehicle->plate}. ¿Cuál quieres finalizar?"
            . ($open->count() > $shown->count() ? " Se muestran las {$shown->count()} más antiguas." : '');
        $message = $this->save(ConversationContext::workshop($first->store_id), $phone, 'assistant', $body);

        WhatsAppService::sendList($phone, $body, 'Elegir orden', $rows, $message->id);
    }

    private function opened(WorkOrder $order): string
    {
        return 'Abierta el ' . $order->created_at->setTimezone($order->store->localTimezone())->format('d/m H:i')
            . ($order->createdByManager ? " por {$order->createdByManager->name}" : '') . '.';
    }

    private function openedShort(WorkOrder $order): string
    {
        return $order->created_at->setTimezone($order->store->localTimezone())->format('d/m')
            . ($order->createdByManager ? " {$order->createdByManager->name}" : '');
    }

    private function reply(ConversationContext $context, string $phone, string $text): void
    {
        WhatsAppService::sendMessage($phone, $text, $this->save($context, $phone, 'assistant', $text)->id);
    }

    private function save(ConversationContext $context, string $phone, string $role, string $content): WhatsAppMessage
    {
        return WhatsAppMessage::create([...$context->attributes(), 'customer_phone' => $phone, 'role' => $role, 'content' => $content]);
    }
}
