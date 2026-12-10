<?php

namespace App\Jobs;

use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Models\WorkOrder;
use App\Models\WorkOrderReportDelivery;
use App\Services\Conversations\ConversationContext;
use App\Services\Identity\IdentityService;
use App\Services\WhatsAppService;
use App\Services\Workshop\WorkOrderReportFormatter;
use App\Services\Workshop\WorkOrderReportService;
use App\Support\LogContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Envía UN intento de informe (fila en estado queued). Un solo intento por
 * job: reintentar automáticamente podría duplicar el mensaje al cliente; el
 * reintento es una nueva solicitud del taller tras un fallo.
 */
class SendWorkOrderReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(
        public int $deliveryId,
        public ?int $templateId = null,
    ) {}

    public function handle(WorkOrderReportFormatter $formatter, IdentityService $identity): void
    {
        $delivery = WorkOrderReportDelivery::withoutGlobalScope('store')->find($this->deliveryId);

        if (!$delivery || $delivery->status !== WorkOrderReportDelivery::QUEUED) {
            return;
        }

        $order = WorkOrder::withoutGlobalScope('store')->with(['items', 'vehicle', 'store'])->findOrFail($delivery->work_order_id);

        try {
            $template = $this->templateId ? WhatsAppTemplate::find($this->templateId) : null;

            if ($delivery->channel === WorkOrderReportDelivery::CHANNEL_TEMPLATE && !$template?->isApproved()) {
                $this->finish($delivery, $order, false, 'La plantilla dejó de estar aprobada.');

                return;
            }

            $text = $formatter->text($order);
            // Queda en el historial del destinatario (propietario o contacto sin registro).
            $context = $identity->resolve($delivery->recipient_phone)->isRegisteredOwner()
                ? ConversationContext::owner()
                : ConversationContext::guest();

            $message = WhatsAppMessage::create([
                ...$context->attributes(),
                'customer_phone' => $delivery->recipient_phone,
                'role' => 'assistant',
                'content' => $text,
            ]);

            $sent = $template
                ? WhatsAppService::sendTemplateMessage($delivery->recipient_phone, $template->name, $template->language, $formatter->templateVariables($template, $order), $message->id)
                : WhatsAppService::sendMessage($delivery->recipient_phone, $text, $message->id);

            $delivery->whatsapp_message_id = $message->id;
            $delivery->wamid = $message->fresh()->wamid;
            $this->finish($delivery, $order, $sent, $sent ? null : 'WhatsApp rechazó el envío.');
        } catch (\Throwable $e) {
            Log::error('WORK_ORDER_REPORT_ERROR', ['delivery_id' => $delivery->id, ...LogContext::exception($e)]);
            $this->finish($delivery, $order, false, 'Error interno al enviar.');
        }
    }

    private function finish(WorkOrderReportDelivery $delivery, WorkOrder $order, bool $sent, ?string $error): void
    {
        $delivery->forceFill([
            'status' => $sent ? WorkOrderReportDelivery::SENT : WorkOrderReportDelivery::FAILED,
            'error' => $error,
            'attempted_at' => now(),
        ])->save();

        $order->forceFill(['report_status' => $sent ? WorkOrder::REPORT_SENT : WorkOrder::REPORT_FAILED])->save();

        // Si el webhook de Meta llegó antes de guardar el wamid aquí, el
        // estado quedó en el mensaje: se aplica ahora (sin retrocesos).
        $reported = $delivery->whatsapp_message_id ? WhatsAppMessage::whereKey($delivery->whatsapp_message_id)->value('delivery_status') : null;
        if ($sent && $delivery->wamid && in_array($reported, [WorkOrderReportDelivery::DELIVERED, WorkOrderReportDelivery::READ, WorkOrderReportDelivery::FAILED], true)) {
            WorkOrderReportService::applyDeliveryStatus($delivery->wamid, $reported);
            $delivery->refresh();
        }

        Log::info('WORK_ORDER_REPORT', [
            'delivery_id' => $delivery->id,
            'work_order_id' => $order->id,
            'channel' => $delivery->channel,
            'status' => $delivery->status,
        ]);
    }
}
