<?php

namespace App\Services\Workshop;

use App\Jobs\SendWorkOrderReport;
use App\Models\ContactConsent;
use App\Models\WorkOrderReportAuthorization;
use App\Services\Identity\ConsentService;
use App\Models\WhatsAppSession;
use App\Models\WhatsAppTemplate;
use App\Models\WorkOrder;
use App\Models\WorkOrderReportDelivery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Envío del informe de una orden al cliente, separado del registro.
 *
 * Al solicitarlo se valida: teléfono, DECLARACIÓN del taller para ESE
 * teléfono y ESA orden, que el cliente no haya revocado directamente las
 * comunicaciones operativas, que no se haya enviado ya esta versión de la
 * orden a ese número, y el canal: texto si el cliente tiene la ventana de
 * 24 h abierta; si no, la plantilla de informe aprobada por Meta. Cada
 * intento queda registrado; un fallido se puede reintentar sin duplicar.
 *
 * report_status de la orden es SOLO el estado del informe (pending, sending,
 * sent, failed), no el estado del trabajo.
 */
class WorkOrderReportService
{
    public function __construct(private readonly ConsentService $consents) {}

    /** @throws WorkOrderException si la orden no es del taller */
    public function request(WorkOrder $order, WorkOrderActor $actor): ReportRequestResult
    {
        if ($order->store_id !== $actor->store->id) {
            throw new WorkOrderException('not_found', 'Orden no encontrada.');
        }

        // Serializa solicitudes simultáneas (dos clics, WhatsApp + panel).
        $lock = Cache::lock("work-order-report:{$order->id}", 30);

        if (!$lock->get()) {
            return new ReportRequestResult(ReportRequestResult::IN_PROGRESS);
        }

        try {
            $order = WorkOrder::withoutGlobalScope('store')->findOrFail($order->id);

            if (!$order->customer_phone) {
                return new ReportRequestResult(ReportRequestResult::MISSING_PHONE);
            }

            if (!$this->isAuthorized($order)) {
                return new ReportRequestResult(ReportRequestResult::NOT_AUTHORIZED);
            }

            $deliveries = WorkOrderReportDelivery::withoutGlobalScope('store')->where('work_order_id', $order->id);

            // Un intento todavía en cola (cualquier versión): no se apila otro.
            if ($queued = (clone $deliveries)->where('status', WorkOrderReportDelivery::QUEUED)->latest('id')->first()) {
                return new ReportRequestResult(ReportRequestResult::IN_PROGRESS, $queued);
            }

            // Ya enviado esta MISMA versión a este número: no se repite. Tras
            // una corrección (nueva versión) el taller puede pedir el reenvío.
            $active = (clone $deliveries)
                ->where('recipient_phone', $order->customer_phone)
                ->where('order_revision', $order->revision)
                ->whereIn('status', WorkOrderReportDelivery::ACTIVE_STATUSES)
                ->latest('id')
                ->first();

            if ($active) {
                return new ReportRequestResult(ReportRequestResult::ALREADY_SENT, $active);
            }

            $template = null;
            if (!WhatsAppSession::canReceiveFreeText($order->customer_phone)) {
                $template = WhatsAppTemplate::approvedFor(WhatsAppTemplate::PURPOSE_WORK_ORDER_REPORT);

                if (!$template) {
                    return new ReportRequestResult(ReportRequestResult::TEMPLATE_UNAVAILABLE);
                }
            }

            $delivery = DB::transaction(function () use ($order, $actor, $template) {
                $delivery = WorkOrderReportDelivery::create([
                    'work_order_id' => $order->id,
                    'order_revision' => $order->revision,
                    'store_id' => $order->store_id,
                    'recipient_phone' => $order->customer_phone,
                    'channel' => $template ? WorkOrderReportDelivery::CHANNEL_TEMPLATE : WorkOrderReportDelivery::CHANNEL_TEXT,
                    'template_name' => $template?->name,
                    'status' => WorkOrderReportDelivery::QUEUED,
                    'requested_via' => $actor->channel,
                    ...$actor->attribution('requested_by_store_manager_id', 'requested_by_user_id'),
                ]);

                $order->forceFill(['report_status' => WorkOrder::REPORT_SENDING])->save();

                return $delivery;
            });
        } finally {
            $lock->release();
        }

        SendWorkOrderReport::dispatch($delivery->id, $template?->id);

        return new ReportRequestResult(ReportRequestResult::QUEUED, $delivery->fresh());
    }

    /**
     * Autorización operativa vigente para el teléfono ACTUAL de la orden:
     * - declaración explícita del taller para esta orden y este número, y
     * - el cliente no revocó directamente las comunicaciones operativas (si
     *   su último registro propio es una revocación, prevalece sobre
     *   cualquier declaración del taller).
     */
    public function isAuthorized(WorkOrder $order): bool
    {
        return $this->authorizationProblem($order) === null;
    }

    /** null si está autorizada; si no, el motivo (texto para el taller). */
    public function authorizationProblem(WorkOrder $order): ?string
    {
        if (!$order->customer_phone) {
            return 'La orden no tiene teléfono del cliente.';
        }

        $declaration = $order->report_authorization_id ? WorkOrderReportAuthorization::find($order->report_authorization_id) : null;

        if (!$declaration || $declaration->work_order_id !== $order->id || $declaration->customer_phone !== $order->customer_phone) {
            return 'Falta que el taller confirme que el cliente autorizó recibir el informe en este número.';
        }

        if ($this->consents->latest($order->customer_phone, ContactConsent::PURPOSE_WORK_NOTIFICATIONS)?->granted === false) {
            return 'El cliente pidió directamente no recibir comunicaciones operativas.';
        }

        return null;
    }

    /** Estado reportado por Meta (webhook) para un informe enviado. */
    public static function applyDeliveryStatus(string $wamid, string $status, ?array $errors = null): void
    {
        $rank = [WorkOrderReportDelivery::QUEUED => 0, WorkOrderReportDelivery::SENT => 1, WorkOrderReportDelivery::DELIVERED => 2, WorkOrderReportDelivery::READ => 3];

        WorkOrderReportDelivery::withoutGlobalScope('store')->where('wamid', $wamid)->get()
            ->each(function (WorkOrderReportDelivery $delivery) use ($status, $errors, $rank) {
                if ($status === WorkOrderReportDelivery::FAILED) {
                    // Un fallo tardío no deshace una entrega ya confirmada.
                    if (in_array($delivery->status, [WorkOrderReportDelivery::DELIVERED, WorkOrderReportDelivery::READ, WorkOrderReportDelivery::FAILED], true)) {
                        return;
                    }

                    $delivery->update(['status' => WorkOrderReportDelivery::FAILED, 'error' => mb_strimwidth((string) ($errors[0]['title'] ?? $errors[0]['code'] ?? 'Fallo reportado por Meta'), 0, 250)]);

                    // Solo si es el último intento (un fallo viejo no pisa un reenvío).
                    $latest = WorkOrderReportDelivery::withoutGlobalScope('store')->where('work_order_id', $delivery->work_order_id)->max('id');
                    if ($latest === $delivery->id) {
                        WorkOrder::withoutGlobalScope('store')->whereKey($delivery->work_order_id)->update(['report_status' => WorkOrder::REPORT_FAILED]);
                    }

                    return;
                }

                // Sin retrocesos (read no vuelve a delivered).
                if (isset($rank[$status], $rank[$delivery->status]) && $rank[$status] > $rank[$delivery->status]) {
                    $delivery->update(['status' => $status]);
                }
            });
    }
}
