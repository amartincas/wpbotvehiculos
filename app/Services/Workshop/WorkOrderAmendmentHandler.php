<?php

namespace App\Services\Workshop;

use App\Models\StoreManager;
use App\Models\WhatsAppMessage;
use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;
use App\Services\Conversations\ConversationContext;
use App\Services\Identity\IdentityService;
use App\Services\WhatsAppService;
use App\Support\Phone;
use Illuminate\Support\Facades\Log;

/**
 * Botones de las propuestas de cambios sobre órdenes abiertas, atendidos
 * SIN IA (WorkOrderAmendmentService):
 *   wou:{y|e|n}:{propuesta}:{versión}       Guardar cambios / Corregir / Descartar
 *   wou:s:{propuesta}:{versión}:{orden}      orden elegida en la lista
 *
 * Al pulsar, el backend vuelve a autorizar a quien pulsa como gestor activo
 * del taller de la propuesta, y solo el gestor que la propuso puede
 * decidirla. Guardar vuelve a validar estado, revisión y huellas.
 */
class WorkOrderAmendmentHandler
{
    public function __construct(
        private readonly IdentityService $identity,
        private readonly WorkOrderAmendmentService $amendments,
    ) {}

    public static function handles(?string $replyId): bool
    {
        return $replyId !== null && str_starts_with($replyId, WorkOrderAmendmentService::BUTTON_PREFIX);
    }

    public function handle(string $from, string $replyId, ?string $wamid): void
    {
        $button = WorkOrderAmendmentService::parseButton($replyId);
        $draft = $button ? WorkOrderDraft::withoutGlobalScope('store')->amendments()->find($button['draft_id']) : null;
        $context = $draft ? $this->identity->authorizeContext($this->identity->resolve($from), "store:{$draft->store_id}") : null;
        $manager = $context ? StoreManager::with('store')->where('store_id', $draft->store_id)->where('phone', Phone::normalize($from))->where('is_active', true)->first() : null;

        // Solo el gestor que la propuso decide su propuesta.
        if (!$manager || $manager->id !== $draft->store_manager_id) {
            Log::warning('WORKSHOP_AMENDMENT_BUTTON_REJECTED', ['message_id' => $wamid, 'reason' => $button ? 'not_authorized' : 'malformed']);
            WhatsAppService::sendMessage($from, 'Esa opción ya no está disponible para tu número.');

            return;
        }

        $this->save($context, $from, 'user', '[Botón] ' . match ($button['action']) {
            WorkOrderAmendmentService::ACTION_SAVE => 'Guardar cambios',
            WorkOrderAmendmentService::ACTION_CORRECT => 'Corregir',
            WorkOrderAmendmentService::ACTION_DISCARD => 'Descartar',
            default => "Orden #{$button['order_id']}",
        });

        $actor = WorkOrderActor::whatsapp($manager, $wamid);
        Log::info('WORKSHOP_AMENDMENT_BUTTON', ['message_id' => $wamid, 'draft_id' => $draft->id, 'action' => $button['action']]);

        try {
            match ($button['action']) {
                WorkOrderAmendmentService::ACTION_SELECT => $this->select($context, $from, $draft, $button, $actor),
                WorkOrderAmendmentService::ACTION_SAVE => $this->confirm($context, $from, $draft, $button, $actor),
                WorkOrderAmendmentService::ACTION_CORRECT => $this->correct($context, $from, $draft, $button, $actor),
                default => $this->discard($context, $from, $draft, $actor),
            };
        } catch (WorkOrderException $e) {
            $this->reply($context, $from, $e->getMessage() . (in_array($e->errorCode, ['invalid_operation', 'invalid_data', 'no_changes'], true) ? ' ' . implode(' ', $e->errors) . ' No se guardó nada: dime de nuevo los cambios.' : ''));
        }
    }

    /** @throws WorkOrderException */
    private function select(ConversationContext $context, string $from, WorkOrderDraft $draft, array $button, WorkOrderActor $actor): void
    {
        $result = $this->amendments->select($draft, $button['version'], $button['order_id'], $actor);

        if (!$this->amendments->sendPreview($result['draft'], $from)) {
            $this->reply($context, $from, self::PREVIEW_FAILED);
        }
    }

    /** @throws WorkOrderException */
    private function confirm(ConversationContext $context, string $from, WorkOrderDraft $draft, array $button, WorkOrderActor $actor): void
    {
        try {
            $result = $this->amendments->confirm($draft, $button['version'], $actor);
        } catch (WorkOrderException $e) {
            if (!in_array($e->errorCode, ['stale_version', 'order_finalized'], true) || !$draft->work_order_id) {
                throw $e;
            }

            // Desactualizada: nada se guardó; se muestra la versión vigente para pedir los cambios otra vez.
            $order = WorkOrder::withoutGlobalScope('store')->with(['vehicle', 'items'])->find($draft->work_order_id);
            $this->reply($context, $from, $e->getMessage() . ' No se guardó nada.'
                . ($order?->isOpen() ? ' Esta es la orden vigente; dime de nuevo los cambios y te enviaré una vista previa nueva.' : ''));

            if ($order?->isOpen()) {
                $this->amendments->sendText($order->store_id, $from, $this->amendments->orderText($order));
            }

            return;
        }

        $order = $result['order'];

        if (!$result['applied']) {
            $this->reply($context, $from, "Esos cambios ya se guardaron en la orden #{$order->id}. No se aplicaron de nuevo.");

            return;
        }

        $this->reply($context, $from, "✅ Cambios guardados en la orden #{$order->id} (revisión {$order->revision}). La orden sigue ABIERTA; finalízala cuando termines. Así quedó:");
        $this->amendments->sendText($order->store_id, $from, $this->amendments->orderText($order));
    }

    /** @throws WorkOrderException */
    private function correct(ConversationContext $context, string $from, WorkOrderDraft $draft, array $button, WorkOrderActor $actor): void
    {
        $draft = $this->amendments->startCorrection($draft, $button['version'], $actor);

        $this->reply($context, $from, "Escribe cómo deben quedar los cambios de la orden #{$draft->work_order_id} (todos los que quieres hacer, no solo la corrección). Te enviaré una vista previa nueva; mientras tanto no se guardó nada.");
    }

    /** @throws WorkOrderException */
    private function discard(ConversationContext $context, string $from, WorkOrderDraft $draft, WorkOrderActor $actor): void
    {
        $draft = $this->amendments->discard($draft, $actor);

        $this->reply($context, $from, 'Cambios descartados.' . ($draft->work_order_id ? " La orden #{$draft->work_order_id} no cambió." : ' Ninguna orden cambió.'));
    }

    public const PREVIEW_FAILED = '⚠️ No pude enviarte la vista previa con los botones. No se guardó ningún cambio: pídeme de nuevo los cambios en unos minutos.';

    private function reply(ConversationContext $context, string $phone, string $text): void
    {
        WhatsAppService::sendMessage($phone, $text, $this->save($context, $phone, 'assistant', $text)->id);
    }

    private function save(ConversationContext $context, string $phone, string $role, string $content): WhatsAppMessage
    {
        return WhatsAppMessage::create([...$context->attributes(), 'customer_phone' => $phone, 'role' => $role, 'content' => $content]);
    }
}
