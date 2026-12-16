<?php

namespace App\Services\Workshop;

use App\Models\StoreManager;
use App\Models\WhatsAppMessage;
use App\Models\WorkOrder;
use App\Services\Conversations\ConversationContext;
use App\Services\Identity\IdentityService;
use App\Services\WhatsAppService;
use App\Support\Phone;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Botones de envío deliberado del informe por WhatsApp, atendidos SIN IA:
 *   wor:{s|r}:{orden}:{revisión}:{nonce}
 * - s: enviar (primer envío o reintento tras un fallo definitivo),
 * - r: reenviar una revisión ya entregada, o «Enviar igualmente» tras un
 *   resultado desconocido (con la advertencia registrada en la entrega).
 *
 * Cada botón lleva un nonce NUEVO: su request_key es «wor:{nonce}», así una
 * doble pulsación del mismo botón no crea dos entregas y cada reenvío
 * posterior necesita un botón nuevo. La revisión del botón solo se compara:
 * un botón antiguo nunca envía una revisión obsoleta. El backend vuelve a
 * autorizar al gestor del taller que pulsa.
 */
class WorkshopReportHandler
{
    public const PREFIX = 'wor:';

    private const PATTERN = '/^wor:(s|r):(\d+):(\d+):([a-z0-9]{12})$/';

    public function __construct(
        private readonly IdentityService $identity,
        private readonly WorkOrderReportService $reports,
    ) {}

    public static function handles(?string $replyId): bool
    {
        return $replyId !== null && str_starts_with($replyId, self::PREFIX);
    }

    /**
     * Ofrece al gestor el botón que corresponde al estado del informe de la
     * revisión vigente: «Reenviar informe» si ya se entregó, «Enviar
     * igualmente» (con advertencia) si el resultado es desconocido, o
     * «Enviar informe» si aún no se envió.
     */
    public function sendPrompt(WorkOrder $order, string $managerPhone): bool
    {
        $order = $order->fresh(['vehicle']);

        // Orden abierta: no hay nada que enviar todavía (el servicio lo bloquearía).
        if (!$order->isFinalized()) {
            $body = "Orden #{$order->id} ({$order->vehicle->plate}): " . ReportRequestResult::MESSAGES[ReportRequestResult::ORDER_OPEN];

            return WhatsAppService::sendMessage($managerPhone, $body, $this->save(ConversationContext::workshop($order->store_id), $managerPhone, 'assistant', $body)->id);
        }

        $masked = '***' . substr(Phone::reportRecipient((string) $order->customer_phone), -4);
        $nonce = Str::lower(Str::random(12));

        [$action, $title, $body] = match ($order->report_status) {
            WorkOrder::REPORT_SENT => ['r', 'Reenviar informe', "Orden #{$order->id} ({$order->vehicle->plate}): el informe de esta versión ya se envió a {$masked}. ¿Quieres reenviarlo?"],
            WorkOrder::REPORT_UNKNOWN => ['r', 'Enviar igualmente', "Orden #{$order->id} ({$order->vehicle->plate}): no sabemos si el cliente recibió el informe enviado a {$masked}; puede que ya lo tenga y enviarlo otra vez lo duplicaría. Usa este botón solo si decides enviarlo de todos modos (pasados " . WorkOrderReportService::RESEND_UNKNOWN_AFTER_MINUTES . ' minutos del intento).'],
            default => ['s', 'Enviar informe', "Orden #{$order->id} ({$order->vehicle->plate}): el informe de la versión vigente no se ha enviado a {$masked}. ¿Enviarlo?"],
        };

        $context = ConversationContext::workshop($order->store_id);
        $message = $this->save($context, $managerPhone, 'assistant', $body);

        return WhatsAppService::sendButtons($managerPhone, $body, [
            self::PREFIX . "{$action}:{$order->id}:{$order->revision}:{$nonce}" => $title,
        ], $message->id);
    }

    public function handle(string $from, string $replyId, ?string $wamid): void
    {
        $button = preg_match(self::PATTERN, $replyId, $m)
            ? ['action' => $m[1], 'order_id' => (int) $m[2], 'revision' => (int) $m[3], 'nonce' => $m[4]]
            : null;

        $order = $button ? WorkOrder::withoutGlobalScope('store')->find($button['order_id']) : null;
        $context = $order ? $this->identity->authorizeContext($this->identity->resolve($from), "store:{$order->store_id}") : null;
        $manager = $context ? StoreManager::with('store')->where('store_id', $order->store_id)->where('phone', Phone::normalize($from))->where('is_active', true)->first() : null;

        if (!$manager) {
            Log::warning('WORKSHOP_REPORT_BUTTON_REJECTED', ['message_id' => $wamid, 'reason' => $button ? 'not_authorized' : 'malformed']);
            WhatsAppService::sendMessage($from, 'Esa opción ya no está disponible para tu número.');

            return;
        }

        $this->save($context, $from, 'user', '[Botón] ' . ($button['action'] === 'r' ? 'Reenviar informe' : 'Enviar informe'));

        try {
            $result = $this->reports->request(
                $order,
                WorkOrderActor::whatsapp($manager, $wamid),
                $button['action'] === 'r' ? WorkOrderReportService::MODE_RESEND : WorkOrderReportService::MODE_SEND,
                self::PREFIX . $button['nonce'],
                $button['revision'],
            );
        } catch (WorkOrderException $e) {
            $this->reply($context, $from, $e->getMessage());

            return;
        }

        Log::info('WORKSHOP_REPORT_BUTTON', ['message_id' => $wamid, 'action' => $button['action'], 'result' => $result->code]);

        $text = $result->code === ReportRequestResult::NOT_AUTHORIZED
            ? ($this->reports->authorizationProblem($order->fresh()) ?? $result->message())
            : $result->message();

        $this->reply($context, $from, "Orden #{$order->id}: {$text}");

        // Botón antiguo o informe ya entregado: se ofrece la acción vigente con un botón nuevo.
        if (in_array($result->code, [ReportRequestResult::STALE_REVISION, ReportRequestResult::ALREADY_SENT, ReportRequestResult::NOT_SENT_YET], true)) {
            $this->sendPrompt($order, $from);
        }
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
