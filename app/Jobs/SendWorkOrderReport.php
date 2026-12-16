<?php

namespace App\Jobs;

use App\Models\Contact;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Models\WorkOrder;
use App\Models\WorkOrderReportDelivery;
use App\Services\Conversations\ConversationContext;
use App\Services\Identity\IdentityService;
use App\Services\Platform\PlatformSettings;
use App\Services\WhatsAppService;
use App\Services\Workshop\WorkOrderReportService;
use App\Support\DeliveryStatus;
use App\Support\Phone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Envía UN intento de informe (entrega en estado queued) con su instantánea.
 *
 * - T1 (claim): con la entrega bloqueada, verifica el hash de la
 *   instantánea y guarda authorized_at. Solo reserva la entrega para este
 *   job; NO compromete el envío.
 * - T2 (gate), inmediatamente antes de HTTP, con bloqueos orden → entrega →
 *   contacto del destinatario: orden finalizada, revisión, destinatario, autorización (lectura
 *   bloqueante del consentimiento), número emisor, plantilla y hash. Crea el
 *   mensaje local (delivery_status = sending) y confirma attempted_at: ese
 *   instante es el punto sin retorno. Un cambio confirmado antes de T2
 *   impide el envío; uno posterior no lo detiene.
 * - HTTP: el cuerpo guardado, byte a byte, sin transacción abierta.
 * - T3: resultado (sent | failed | unknown_outcome) y report_status.
 *
 * Un solo intento por job ($tries = 1): nunca se reintenta solo.
 */
class SendWorkOrderReport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** @param int|null $templateId heredado de jobs encolados antes de la instantánea; no se usa */
    public function __construct(
        public int $deliveryId,
        public ?int $templateId = null,
    ) {}

    public function handle(IdentityService $identity, WorkOrderReportService $reports): void
    {
        if ($this->claim()) {
            $this->gateAndSend($identity, $reports);
        }
    }

    /** T1: reserva la entrega. false si no le corresponde a este job. */
    public function claim(): bool
    {
        $failedOrderId = null;

        $claimed = DB::transaction(function () use (&$failedOrderId) {
            $delivery = WorkOrderReportDelivery::withoutGlobalScope('store')->lockForUpdate()->find($this->deliveryId);

            if (!$delivery || $delivery->status !== WorkOrderReportDelivery::QUEUED || $delivery->authorized_at !== null) {
                return false;
            }

            $problem = match (true) {
                blank($delivery->request_body) => [WorkOrderReportDelivery::ERROR_NO_SNAPSHOT, 'La entrega no tiene instantánea del informe; solicítalo de nuevo.'],
                !$this->snapshotIntact($delivery) => [WorkOrderReportDelivery::ERROR_SNAPSHOT_MISMATCH, 'La instantánea del informe no coincide con su huella; no se envió.'],
                default => null,
            };

            if ($problem) {
                // T1 solo bloquea la entrega: el estado de la orden se recalcula después.
                $this->fail($delivery, ...$problem, sync: false);
                $failedOrderId = $delivery->work_order_id;

                return false;
            }

            $delivery->forceFill(['authorized_at' => now()])->save();

            return true;
        });

        if ($failedOrderId) {
            WorkOrderReportService::syncReportStatus($failedOrderId);
        }

        return $claimed;
    }

    /**
     * T2 → HTTP → T3. Público para las pruebas de concurrencia (un job lento
     * que ya pasó T1 compite con la conciliación o con una revocación).
     */
    public function gateAndSend(IdentityService $identity, WorkOrderReportService $reports): void
    {
        $gate = DB::transaction(function () use ($identity, $reports) {
            $orderId = WorkOrderReportDelivery::withoutGlobalScope('store')->whereKey($this->deliveryId)->value('work_order_id');
            $order = $orderId ? WorkOrder::withoutGlobalScope('store')->lockForUpdate()->find($orderId) : null;
            $delivery = WorkOrderReportDelivery::withoutGlobalScope('store')->lockForUpdate()->find($this->deliveryId);

            if (!$order || !$delivery || $delivery->status !== WorkOrderReportDelivery::QUEUED || $delivery->attempted_at !== null) {
                return null;
            }

            // Bloqueo común con el registro/revocación de consentimientos.
            $contactId = $identity->contactFor($delivery->recipient_phone)->id;
            $contact = Contact::whereKey($contactId)->lockForUpdate()->first();
            $credentials = PlatformSettings::whatsapp();

            $problem = match (true) {
                !$this->snapshotIntact($delivery) => [WorkOrderReportDelivery::ERROR_SNAPSHOT_MISMATCH, 'La instantánea del informe no coincide con su huella; no se envió.'],
                !$order->isFinalized() => [WorkOrderReportDelivery::ERROR_ORDER_OPEN, 'La orden no está finalizada; no se envió.'],
                (int) $order->revision !== (int) $delivery->order_revision => [WorkOrderReportDelivery::ERROR_STALE_REVISION, 'La orden cambió antes del envío; no se envió esta versión.'],
                !$order->customer_phone || Phone::reportRecipient($order->customer_phone) !== $delivery->recipient_phone => [WorkOrderReportDelivery::ERROR_RECIPIENT_CHANGED, 'El teléfono del cliente cambió antes del envío; no se envió.'],
                ($why = $reports->authorizationProblem($order, $contact)) !== null => [WorkOrderReportDelivery::ERROR_NOT_AUTHORIZED, $why],
                !$credentials->isComplete() => [WorkOrderReportDelivery::ERROR_NOT_CONFIGURED, 'Número central de WhatsApp sin configurar.'],
                $credentials->phoneNumberId !== $delivery->sender_phone_number_id => [WorkOrderReportDelivery::ERROR_SENDER_CHANGED, 'El número emisor cambió desde la solicitud; solicítalo de nuevo.'],
                $delivery->channel === WorkOrderReportDelivery::CHANNEL_TEMPLATE && !$this->templateApproved($delivery) => [WorkOrderReportDelivery::ERROR_TEMPLATE_UNAPPROVED, 'La plantilla dejó de estar aprobada.'],
                default => null,
            };

            if ($problem) {
                $this->fail($delivery, ...$problem);

                return null;
            }

            // Queda en el historial del destinatario (propietario o contacto sin registro).
            $context = $identity->resolve($delivery->recipient_phone)->isRegisteredOwner()
                ? ConversationContext::owner()
                : ConversationContext::guest();

            $message = WhatsAppMessage::create([
                ...$context->attributes(),
                'customer_phone' => $delivery->recipient_phone,
                'role' => 'assistant',
                'content' => $delivery->report_text,
                'delivery_status' => DeliveryStatus::SENDING,
            ]);

            // Punto sin retorno: confirmado ANTES de llamar a Meta.
            $delivery->forceFill(['whatsapp_message_id' => $message->id, 'attempted_at' => now()])->save();

            return [$delivery->sender_phone_number_id, $delivery->request_body, $message->id];
        });

        if (!$gate) {
            return;
        }

        [$phoneNumberId, $body, $messageId] = $gate;

        $result = WhatsAppService::sendRawBody($phoneNumberId, $body, $messageId);

        $this->record($result, $messageId);
    }

    /** T3: guarda el resultado del intento sin retroceder estados ya informados por webhook. */
    private function record(array $result, int $messageId): void
    {
        DB::transaction(function () use ($result, $messageId) {
            $orderId = WorkOrderReportDelivery::withoutGlobalScope('store')->whereKey($this->deliveryId)->value('work_order_id');
            WorkOrder::withoutGlobalScope('store')->lockForUpdate()->find($orderId);
            $delivery = WorkOrderReportDelivery::withoutGlobalScope('store')->lockForUpdate()->find($this->deliveryId);
            $message = WhatsAppMessage::lockForUpdate()->find($messageId);

            $incoming = match ($result['outcome']) {
                WhatsAppService::OUTCOME_ACCEPTED => DeliveryStatus::SENT,
                WhatsAppService::OUTCOME_REJECTED => DeliveryStatus::FAILED,
                default => DeliveryStatus::UNKNOWN,
            };

            if ($result['wamid'] && blank($delivery->wamid)) {
                $delivery->wamid = $result['wamid'];
            }

            $delivery->responded_at = now();

            if ($next = DeliveryStatus::next($delivery->status, $incoming, filled($delivery->wamid))) {
                $delivery->status = $next === DeliveryStatus::UNKNOWN ? WorkOrderReportDelivery::UNKNOWN : $next;
                [$delivery->error_code, $delivery->error] = match ($next) {
                    DeliveryStatus::FAILED => [WorkOrderReportDelivery::ERROR_META_REJECTED, $result['detail'] ?? 'WhatsApp rechazó el envío.'],
                    DeliveryStatus::UNKNOWN => [WorkOrderReportDelivery::ERROR_NO_RESPONSE, 'Sin confirmación de WhatsApp: puede que el cliente ya lo tenga.'],
                    default => [null, null],
                };
            }

            if ($message) {
                if ($result['wamid'] && blank($message->wamid)) {
                    $message->wamid = $result['wamid'];
                }

                if ($messageNext = DeliveryStatus::next($message->delivery_status, $incoming, filled($message->wamid))) {
                    $message->delivery_status = $messageNext;

                    if ($messageNext === DeliveryStatus::FAILED) {
                        $message->delivery_error = json_encode(['detail' => $result['detail']], JSON_UNESCAPED_UNICODE);
                    }
                }

                $message->save();

                // Un webhook llegó antes que esta respuesta: su estado se aplica ahora (sin retrocesos).
                if ($reported = DeliveryStatus::next($delivery->status, (string) $message->delivery_status, filled($delivery->wamid))) {
                    $delivery->status = $reported === DeliveryStatus::UNKNOWN ? WorkOrderReportDelivery::UNKNOWN : $reported;
                }
            }

            $delivery->save();
            WorkOrderReportService::syncReportStatus($delivery->work_order_id);

            Log::info('WORK_ORDER_REPORT', [
                'delivery_id' => $delivery->id,
                'work_order_id' => $delivery->work_order_id,
                'kind' => $delivery->kind,
                'channel' => $delivery->channel,
                'status' => $delivery->status,
            ]);
        });
    }

    private function snapshotIntact(WorkOrderReportDelivery $delivery): bool
    {
        return filled($delivery->request_body)
            && filled($delivery->content_sha256)
            && hash_equals($delivery->content_sha256, hash('sha256', $delivery->request_body));
    }

    private function templateApproved(WorkOrderReportDelivery $delivery): bool
    {
        return (bool) WhatsAppTemplate::where('name', $delivery->template_name)
            ->when($delivery->template_language, fn ($q) => $q->where('language', $delivery->template_language))
            ->get()
            ->first(fn (WhatsAppTemplate $t) => $t->isApproved());
    }

    /** Fallo definitivo: el mensaje no salió (no hay WAMID). */
    private function fail(WorkOrderReportDelivery $delivery, string $code, string $error, bool $sync = true): void
    {
        $delivery->forceFill(['status' => WorkOrderReportDelivery::FAILED, 'error_code' => $code, 'error' => mb_strimwidth($error, 0, 250)])->save();

        if ($sync) {
            WorkOrderReportService::syncReportStatus($delivery->work_order_id);
        }

        Log::info('WORK_ORDER_REPORT', ['delivery_id' => $delivery->id, 'work_order_id' => $delivery->work_order_id, 'status' => WorkOrderReportDelivery::FAILED, 'error_code' => $code]);
    }
}
