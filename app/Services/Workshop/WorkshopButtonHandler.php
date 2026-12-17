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
 * Botones del taller por WhatsApp, atendidos SIN IA (acción explícita y
 * estructurada del mecánico):
 * - wod:{ok|another|edit|no}:{borrador}:{versión}  abrir la orden (solo la
 *   abre; «another» confirma abrir otra de una placa que ya tiene órdenes
 *   abiertas) / corregir / cancelar una propuesta de orden,
 * - woa:{yes|no}:{orden}:{teléfono}        declarar (o no) que el cliente
 *   autorizó el informe de una orden ya registrada.
 *
 * El backend vuelve a autorizar el contexto del taller para el teléfono que
 * pulsa: un id manipulado no da acceso a borradores u órdenes ajenas.
 */
class WorkshopButtonHandler
{
    public const AUTH_PREFIX = 'woa:';

    public function __construct(
        private readonly IdentityService $identity,
        private readonly WorkOrderDraftService $drafts,
        private readonly WorkOrderService $orders,
        private readonly WorkOrderReportService $reports,
    ) {}

    public static function handles(?string $replyId): bool
    {
        return $replyId !== null && (str_starts_with($replyId, WorkOrderDraftService::BUTTON_PREFIX) || str_starts_with($replyId, self::AUTH_PREFIX));
    }

    /**
     * Pide al mecánico, con botones, la declaración para el teléfono actual
     * de la orden. $reason (opcional) antepone por qué se pide (p. ej. el
     * informe no se envió por falta de esta declaración).
     */
    public function sendAuthorizationPrompt(WorkOrder $order, string $managerPhone, ?string $reason = null): bool
    {
        $order->loadMissing('vehicle');
        $body = ($reason !== null ? "{$reason}\n" : '') . "Orden #{$order->id} ({$order->vehicle->plate}). ¿El cliente autorizó recibir el informe de esta orden por WhatsApp en {$order->customer_phone}?\n"
            . '«Autorizó el envío» es una declaración del taller (no del cliente) y queda registrada con tu número y la fecha.'
            . ($order->isOpen() ? ' Declararlo no envía nada: el informe solo se envía cuando la orden esté finalizada.' : '');

        $message = $this->save(ConversationContext::workshop($order->store_id), $managerPhone, 'assistant', $body);

        return WhatsAppService::sendButtons($managerPhone, $body, [
            self::AUTH_PREFIX . "yes:{$order->id}:{$order->customer_phone}" => 'Autorizó el envío',
            self::AUTH_PREFIX . "no:{$order->id}:{$order->customer_phone}" => 'No enviar',
        ], $message->id);
    }

    public function handle(string $from, string $replyId, ?string $wamid): void
    {
        $draftButton = WorkOrderDraftService::parseButton($replyId);
        $authButton = preg_match('/^woa:(yes|no):(\d+):(\d+)$/', $replyId, $m) ? ['action' => $m[1], 'order_id' => (int) $m[2], 'phone' => $m[3]] : null;

        $draft = $draftButton ? WorkOrderDraft::withoutGlobalScope('store')->find($draftButton['draft_id']) : null;
        $order = $authButton ? WorkOrder::withoutGlobalScope('store')->find($authButton['order_id']) : null;
        $storeId = $draft?->store_id ?? $order?->store_id;

        $context = $storeId ? $this->identity->authorizeContext($this->identity->resolve($from), "store:{$storeId}") : null;
        $manager = $context ? StoreManager::with('store')->where('store_id', $storeId)->where('phone', Phone::normalize($from))->where('is_active', true)->first() : null;

        if (!$manager) {
            Log::warning('WORKSHOP_BUTTON_REJECTED', ['message_id' => $wamid, 'reason' => 'not_authorized']);
            WhatsAppService::sendMessage($from, 'Esa opción ya no está disponible para tu número.');

            return;
        }

        $actor = WorkOrderActor::whatsapp($manager, $wamid);
        $this->save($context, $from, 'user', '[Botón] ' . $this->label($replyId));

        $reportPrompt = null;
        $finalizePrompt = null;

        try {
            $followUp = null;
            $reply = $draftButton
                ? $this->handleDraft($draft, $draftButton, $actor, $followUp)
                : $this->handleAuthorization($order, $authButton, $actor, $wamid, $replyId, $reportPrompt, $finalizePrompt);
        } catch (WorkOrderException $e) {
            $reply = $e->getMessage();

            // Vista previa vieja, o ya hay órdenes abiertas de la placa: se
            // muestra la vigente (con «Abrir otra» si corresponde) para decidir.
            if (in_array($e->errorCode, ['stale_version', 'open_order_exists'], true) && in_array($draft?->fresh()?->status, [WorkOrderDraft::PROPOSED, WorkOrderDraft::CORRECTING], true)) {
                $this->reply($context, $from, $reply);

                if (!$this->drafts->sendPreview($draft->fresh(), $from)) {
                    $this->reply($context, $from, \App\Services\AI\Tools\WorkshopTools::PREVIEW_FAILED_NOTICE);
                }

                return;
            }
        }

        Log::info('WORKSHOP_BUTTON', ['message_id' => $wamid, 'button' => implode(':', array_slice(explode(':', $replyId), 0, 2))]);
        $this->reply($context, $from, $reply);

        // Aprobada con teléfono: la autorización del informe se pide APARTE.
        if ($followUp) {
            $this->sendAuthorizationPrompt($followUp, $from);
        }

        // Informe ya entregado o con resultado desconocido: botón explícito de reenvío.
        if ($reportPrompt) {
            app(WorkshopReportHandler::class)->sendPrompt($reportPrompt, $from);
        }

        // Autorizado con la orden abierta: siguiente paso real, finalizarla (con su resumen y botón).
        if ($finalizePrompt) {
            app(WorkOrderLifecycleHandler::class)->sendConfirmation($finalizePrompt, $from);
        }
    }

    /** @throws WorkOrderException */
    private function handleDraft(?WorkOrderDraft $draft, array $button, WorkOrderActor $actor, ?WorkOrder &$followUp): string
    {
        if ($button['action'] === WorkOrderDraftService::ACTION_REJECT) {
            $this->drafts->reject($draft, $button['version'], $actor);

            return $this->drafts->proposalLabel($draft) . ' cancelada. No se registró ninguna orden.';
        }

        if ($button['action'] === WorkOrderDraftService::ACTION_CORRECT) {
            $draft = $this->drafts->startCorrection($draft, $button['version'], $actor);

            return "Escribe qué quieres corregir de la {$this->drafts->describe($draft)}. Te enviaré una nueva vista previa para revisarla y abrir la orden.";
        }

        $decision = $this->drafts->approve($draft, $button['version'], $actor, $button['action'] === WorkOrderDraftService::ACTION_OPEN_ANOTHER);
        $order = $decision->order;

        if ($decision->code === DraftDecision::ALREADY_APPROVED) {
            return $this->drafts->closedMessage($decision->draft) . ' No se creó otra orden.';
        }

        $text = $this->drafts->openedMessage($decision->draft, $order) . "\nQueda abierta mientras dura la intervención; finalízala cuando termines. El informe solo se envía con la orden finalizada.\n";

        if (!$order->customer_phone) {
            return $text . 'Queda pendiente: la orden no tiene teléfono del cliente. Puedes agregarlo después por aquí.';
        }

        $followUp = $order;

        return $text . 'Puedes confirmar desde ya si el cliente autorizó recibirlo.';
    }

    /** @throws WorkOrderException */
    private function handleAuthorization(?WorkOrder $order, array $button, WorkOrderActor $actor, ?string $wamid, string $replyId, ?WorkOrder &$reportPrompt = null, ?WorkOrder &$finalizePrompt = null): string
    {
        if (!$order) {
            throw new WorkOrderException('not_found', 'Orden no encontrada.');
        }

        if ($button['action'] === 'no') {
            $this->orders->assertOwnOrder($order, $actor);

            return "Entendido: el informe de la Orden #{$order->id} no se enviará y queda pendiente.";
        }

        // Pulsación repetida con la declaración vigente: no se duplica.
        if (!($this->reports->isAuthorized($order) && $order->customer_phone === $button['phone'])) {
            $order = $this->orders->declareReportAuthorization($order, $actor, ReportAuthorizationEvidence::whatsappButton($wamid, $replyId), $button['phone']);
        }

        // Orden abierta: autorizar NO es enviar. Solo queda la declaración; no
        // se crea ninguna entrega. Al finalizar se ofrece el envío.
        if ($order->isOpen()) {
            $order->loadMissing('items');

            // Con un impedimento real (p. ej. el cliente revocó las
            // comunicaciones) no se promete el envío al finalizar.
            if ($problem = $this->reports->authorizationProblem($order)) {
                return "Orden #{$order->id}: autorización registrada como declaración del taller, pero el informe no se podrá enviar: {$problem} No se envió nada.";
            }

            if ($order->items->isNotEmpty()) {
                $finalizePrompt = $order;
            }

            return "✅ Autorización registrada para la Orden #{$order->id} (declaración del taller). No se envió nada: el informe solo se envía cuando la orden esté finalizada.\n"
                . ($order->items->isNotEmpty()
                    ? 'Cuando termines la intervención, finalízala con el botón «Finalizar» del resumen y te ofreceré enviar el informe.'
                    : 'La orden aún no tiene trabajos: agrégalos y, al terminar, pide finalizarla; entonces te ofreceré enviar el informe.');
        }

        // Clave por pulsación: repetir el mismo botón no crea otra entrega.
        $result = $this->reports->request($order, $actor, WorkOrderReportService::MODE_SEND, $wamid ? "woa:{$wamid}" : null);

        if (in_array($result->code, [ReportRequestResult::ALREADY_SENT, ReportRequestResult::OUTCOME_UNKNOWN], true)) {
            $reportPrompt = $order;
        }

        return "Orden #{$order->id}: autorización registrada como declaración del taller.\nInforme: " . ($result->ok() ? $result->message() : ($this->reports->authorizationProblem($order) ?? $result->message()));
    }

    private function label(string $replyId): string
    {
        return match (explode(':', $replyId)[1] ?? '') {
            'ok' => 'Abrir orden',
            'another' => 'Abrir otra',
            'edit' => 'Corregir',
            'no' => str_starts_with($replyId, self::AUTH_PREFIX) ? 'No enviar' : 'Cancelar',
            'yes' => 'Autorizó el envío',
            default => $replyId,
        };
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
