<?php

namespace App\Services\Workshop;

use App\Jobs\SendWorkOrderReport;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSession;
use App\Models\WhatsAppTemplate;
use App\Models\WorkOrder;
use App\Models\WorkOrderReportAuthorization;
use App\Models\WorkOrderReportDelivery;
use App\Services\Identity\ConsentService;
use App\Services\Platform\PlatformSettings;
use App\Support\DeliveryStatus;
use App\Support\Phone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Envío del informe de una orden al cliente, separado del registro.
 *
 * Tres operaciones, cada una una entrega NUEVA (el historial se conserva):
 * - first: primer envío de la revisión vigente al destinatario vigente;
 * - retry: nuevo intento tras un fallo DEFINITIVO (Meta nunca tuvo el mensaje);
 * - resend: reenvío explícito de una revisión ya entregada (o con resultado
 *   desconocido, pasada la espera y con la advertencia registrada).
 *
 * Al solicitar, con la orden bloqueada: teléfono, declaración del taller
 * para ESE número y ESA orden, que el cliente no haya revocado, un solo
 * envío en curso por orden + revisión + destinatario, y la clave de
 * idempotencia (la misma clave nunca crea dos entregas). La instantánea del
 * cuerpo HTTP se arma aquí una sola vez; el job la envía byte a byte.
 *
 * El destinatario es la identidad canónica Phone::reportRecipient().
 * report_status lo calcula SOLO syncReportStatus().
 */
class WorkOrderReportService
{
    public const MODE_SEND = 'send';
    public const MODE_RESEND = 'resend';

    /** Entrega tomada por el job (authorized_at) sin respuesta tras este plazo: se concilia. */
    public const STALE_AFTER_MINUTES = 5;

    /** Entrega en cola que ningún job tomó tras este plazo: no salió, se cierra. */
    public const UNCLAIMED_AFTER_MINUTES = 30;

    /** Espera mínima tras un resultado desconocido antes de permitir «Enviar de todos modos». */
    public const RESEND_UNKNOWN_AFTER_MINUTES = 10;

    public const CALLBACK_PREFIX = 'wrd:';

    public function __construct(
        private readonly ConsentService $consents,
        private readonly WorkOrderReportFormatter $formatter,
    ) {}

    /** @throws WorkOrderException si la orden no es del taller */
    public function request(
        WorkOrder $order,
        WorkOrderActor $actor,
        string $mode = self::MODE_SEND,
        ?string $requestKey = null,
        ?int $expectedRevision = null,
    ): ReportRequestResult {
        if ($order->store_id !== $actor->store->id) {
            throw new WorkOrderException('not_found', 'Orden no encontrada.');
        }

        if ($requestKey !== null && ($existing = $this->byKey($requestKey))) {
            return new ReportRequestResult(ReportRequestResult::DUPLICATE_REQUEST, $existing);
        }

        // Primera barrera entre procesos; la garantía real es el bloqueo de la fila de la orden.
        $lock = Cache::lock("work-order-report:{$order->id}", 30);

        if (!$lock->get()) {
            return new ReportRequestResult(ReportRequestResult::IN_PROGRESS);
        }

        try {
            $result = DB::transaction(fn () => $this->createDelivery($order->id, $actor, $mode, $requestKey, $expectedRevision));
        } catch (UniqueConstraintViolationException $e) {
            // Misma clave en una solicitud concurrente: gana una sola entrega.
            if ($requestKey !== null && ($existing = $this->byKey($requestKey))) {
                return new ReportRequestResult(ReportRequestResult::DUPLICATE_REQUEST, $existing);
            }

            throw $e;
        } finally {
            $lock->release();
        }

        if ($result->ok()) {
            SendWorkOrderReport::dispatch($result->delivery->id);
        }

        return $result;
    }

    private function createDelivery(int $orderId, WorkOrderActor $actor, string $mode, ?string $requestKey, ?int $expectedRevision): ReportRequestResult
    {
        $order = WorkOrder::withoutGlobalScope('store')->with(['items', 'vehicle', 'store'])->lockForUpdate()->findOrFail($orderId);

        // Con la orden bloqueada y lectura bloqueante (última versión
        // confirmada): una solicitud concurrente con la misma clave ya creó su entrega.
        if ($requestKey !== null && ($existing = WorkOrderReportDelivery::withoutGlobalScope('store')->where('request_key', $requestKey)->sharedLock()->first())) {
            return new ReportRequestResult(ReportRequestResult::DUPLICATE_REQUEST, $existing);
        }

        self::reconcileLocked($order);

        // Control central del ciclo de vida: ningún punto de entrada (botón,
        // herramienta, panel o servicio) crea una entrega con la orden abierta.
        if (!$order->isFinalized()) {
            return new ReportRequestResult(ReportRequestResult::ORDER_OPEN);
        }

        // Un botón con una revisión anterior nunca envía: se ofrece la vigente.
        if ($expectedRevision !== null && $expectedRevision !== (int) $order->revision) {
            return new ReportRequestResult(ReportRequestResult::STALE_REVISION);
        }

        if (!$order->customer_phone) {
            return new ReportRequestResult(ReportRequestResult::MISSING_PHONE);
        }

        if ($this->authorizationProblem($order) !== null) {
            return new ReportRequestResult(ReportRequestResult::NOT_AUTHORIZED);
        }

        $recipient = Phone::reportRecipient($order->customer_phone);
        self::supersedeQueued($order, $recipient);

        $current = self::currentDeliveries($order);

        if ($inFlight = $current->whereIn('status', WorkOrderReportDelivery::IN_FLIGHT)->sortByDesc('id')->first()) {
            return new ReportRequestResult(ReportRequestResult::IN_PROGRESS, $inFlight);
        }

        $success = $current->whereIn('status', WorkOrderReportDelivery::SUCCESS)->sortByDesc('id')->first();
        $unknown = $current->where('status', WorkOrderReportDelivery::UNKNOWN)->sortByDesc('id')->first();

        if ($mode === self::MODE_RESEND) {
            if (!$success && !$unknown) {
                return new ReportRequestResult(ReportRequestResult::NOT_SENT_YET);
            }

            if (!$success && ($unknown->attempted_at ?? $unknown->created_at)->gt(now()->subMinutes(self::RESEND_UNKNOWN_AFTER_MINUTES))) {
                return new ReportRequestResult(ReportRequestResult::RESEND_TOO_EARLY, $unknown);
            }

            $kind = WorkOrderReportDelivery::KIND_RESEND;
        } else {
            if ($success) {
                return new ReportRequestResult(ReportRequestResult::ALREADY_SENT, $success);
            }

            if ($unknown) {
                return new ReportRequestResult(ReportRequestResult::OUTCOME_UNKNOWN, $unknown);
            }

            $kind = $current->where('status', WorkOrderReportDelivery::FAILED)->isNotEmpty()
                ? WorkOrderReportDelivery::KIND_RETRY
                : WorkOrderReportDelivery::KIND_FIRST;
        }

        $template = null;
        if (!WhatsAppSession::canReceiveFreeText($recipient)) {
            $template = WhatsAppTemplate::approvedFor(WhatsAppTemplate::PURPOSE_WORK_ORDER_REPORT);

            if (!$template) {
                return new ReportRequestResult(ReportRequestResult::TEMPLATE_UNAVAILABLE);
            }
        }

        $delivery = WorkOrderReportDelivery::create([
            'work_order_id' => $order->id,
            'order_revision' => $order->revision,
            'kind' => $kind,
            'request_key' => $requestKey,
            'store_id' => $order->store_id,
            'recipient_phone' => $recipient,
            'channel' => $template ? WorkOrderReportDelivery::CHANNEL_TEMPLATE : WorkOrderReportDelivery::CHANNEL_TEXT,
            'template_name' => $template?->name,
            'sender_phone_number_id' => PlatformSettings::whatsapp()->phoneNumberId ?: null,
            'report_authorization_id' => $order->report_authorization_id,
            'acknowledged_unknown' => $kind === WorkOrderReportDelivery::KIND_RESEND && !$success,
            'status' => WorkOrderReportDelivery::QUEUED,
            'requested_via' => $actor->channel,
            ...$actor->attribution('requested_by_store_manager_id', 'requested_by_user_id'),
        ]);

        // Instantánea exacta: se serializa UNA vez, con la orden bloqueada.
        $snapshot = $this->formatter->snapshot($order, $recipient, $template, self::callbackData($delivery->id));

        $delivery->forceFill([
            'message_type' => $snapshot['message_type'],
            'template_language' => $snapshot['template_language'],
            'request_body' => $snapshot['body'],
            'content_sha256' => $snapshot['sha256'],
            'report_text' => $snapshot['text'],
        ])->save();

        self::syncReportStatus($order->id);

        return new ReportRequestResult(ReportRequestResult::QUEUED, $delivery->fresh());
    }

    private function byKey(string $requestKey): ?WorkOrderReportDelivery
    {
        return WorkOrderReportDelivery::withoutGlobalScope('store')->where('request_key', $requestKey)->first();
    }

    /**
     * Autorización operativa vigente para el destinatario ACTUAL de la orden:
     * - declaración explícita del taller para esta orden y este número
     *   (comparado en su forma canónica), y
     * - el cliente no revocó directamente las comunicaciones operativas.
     */
    public function isAuthorized(WorkOrder $order): bool
    {
        return $this->authorizationProblem($order) === null;
    }

    /** Motivo que se resuelve con los botones de autorización (falta la declaración del taller). */
    public const MISSING_DECLARATION = 'Falta que el taller confirme que el cliente autorizó recibir el informe en este número.';

    /**
     * null si está autorizada; si no, el motivo (texto para el taller).
     *
     * Con $lockedContact (T2 del envío: contacto ya bloqueado con FOR UPDATE)
     * la lectura del consentimiento es bloqueante y ve la última revocación
     * confirmada aunque la transacción tenga una instantánea anterior.
     */
    public function authorizationProblem(WorkOrder $order, ?Contact $lockedContact = null): ?string
    {
        if (!$order->customer_phone) {
            return 'La orden no tiene teléfono del cliente.';
        }

        $recipient = Phone::reportRecipient($order->customer_phone);
        $declaration = $order->report_authorization_id ? WorkOrderReportAuthorization::find($order->report_authorization_id) : null;

        if (!$declaration || $declaration->work_order_id !== $order->id || Phone::reportRecipient($declaration->customer_phone) !== $recipient) {
            return self::MISSING_DECLARATION;
        }

        $contactId = $lockedContact?->id ?? Contact::where('phone', $recipient)->value('id');
        $consent = $contactId ? $this->consents->latestForContact($contactId, ContactConsent::PURPOSE_WORK_NOTIFICATIONS, locking: $lockedContact !== null) : null;

        if ($consent?->granted === false) {
            return 'El cliente pidió directamente no recibir comunicaciones operativas.';
        }

        return null;
    }

    /**
     * Recalcula report_status con la orden bloqueada, considerando SOLO las
     * entregas de la revisión vigente al destinatario vigente:
     * alguna confirmada → sent; si no, en cola → sending; si no, resultado
     * desconocido → unknown; si no, fallida → failed; ninguna → pending.
     * Un fallo posterior nunca borra un éxito de la misma revisión.
     */
    public static function syncReportStatus(int $orderId): void
    {
        DB::transaction(function () use ($orderId) {
            $order = WorkOrder::withoutGlobalScope('store')->lockForUpdate()->find($orderId);

            if (!$order) {
                return;
            }

            self::reconcileLocked($order);

            $current = $order->customer_phone ? self::currentDeliveries($order) : collect();
            $has = fn (array $statuses) => $current->whereIn('status', $statuses)->isNotEmpty();

            $status = match (true) {
                $has(WorkOrderReportDelivery::SUCCESS) => WorkOrder::REPORT_SENT,
                $has(WorkOrderReportDelivery::IN_FLIGHT) => WorkOrder::REPORT_SENDING,
                $has([WorkOrderReportDelivery::UNKNOWN]) => WorkOrder::REPORT_UNKNOWN,
                $has([WorkOrderReportDelivery::FAILED]) => WorkOrder::REPORT_FAILED,
                default => WorkOrder::REPORT_PENDING,
            };

            if ($order->report_status !== $status) {
                $order->forceFill(['report_status' => $status])->save();
            }
        });
    }

    /** Entregas de la revisión vigente al destinatario vigente (forma canónica). */
    private static function currentDeliveries(WorkOrder $order): Collection
    {
        $recipient = Phone::reportRecipient((string) $order->customer_phone);

        return WorkOrderReportDelivery::withoutGlobalScope('store')
            ->where('work_order_id', $order->id)
            ->where('order_revision', $order->revision)
            ->get()
            ->filter(fn (WorkOrderReportDelivery $d) => Phone::reportRecipient($d->recipient_phone) === $recipient)
            ->values();
    }

    /**
     * Entregas en cola, aún no iniciadas, de otra revisión o destinatario: no
     * deben salir. (Las ya iniciadas —attempted_at— no se tocan.)
     */
    private static function supersedeQueued(WorkOrder $order, string $recipient): void
    {
        WorkOrderReportDelivery::withoutGlobalScope('store')
            ->where('work_order_id', $order->id)
            ->where('status', WorkOrderReportDelivery::QUEUED)
            ->whereNull('attempted_at')
            ->get()
            ->each(function (WorkOrderReportDelivery $d) use ($order, $recipient) {
                $code = match (true) {
                    (int) $d->order_revision !== (int) $order->revision => WorkOrderReportDelivery::ERROR_STALE_REVISION,
                    Phone::reportRecipient($d->recipient_phone) !== $recipient => WorkOrderReportDelivery::ERROR_RECIPIENT_CHANGED,
                    default => null,
                };

                if ($code) {
                    self::closeQueued($d, $code, 'La orden cambió antes del envío; no se envió esta versión.');
                }
            });
    }

    /**
     * Concilia entregas que quedaron a medias (orden ya bloqueada):
     * - tomadas por el job (authorized_at) sin iniciar la llamada HTTP tras
     *   STALE_AFTER_MINUTES: interrupted_before_send. La llamada solo ocurre
     *   después de confirmar attempted_at, así que nunca salió: reintento seguro;
     * - iniciadas (attempted_at) sin respuesta: sent si el mensaje obtuvo
     *   WAMID; si no, unknown_outcome (sin reintento automático);
     * - en cola sin tomar tras UNCLAIMED_AFTER_MINUTES: nunca salió.
     *
     * Cada cierre es una actualización condicional sobre la fila: si el job
     * avanzó entre tanto (su T2 bloquea la misma fila), no se cambia nada.
     */
    private static function reconcileLocked(WorkOrder $order): void
    {
        $stale = now()->subMinutes(self::STALE_AFTER_MINUTES);

        $pending = WorkOrderReportDelivery::withoutGlobalScope('store')
            ->where('work_order_id', $order->id)
            ->where('status', WorkOrderReportDelivery::QUEUED)
            ->where(fn ($q) => $q->where('authorized_at', '<', $stale)
                ->orWhere(fn ($q) => $q->whereNull('authorized_at')->where('created_at', '<', now()->subMinutes(self::UNCLAIMED_AFTER_MINUTES))))
            ->get();

        foreach ($pending as $d) {
            if ($d->attempted_at === null) {
                self::closeQueued($d, WorkOrderReportDelivery::ERROR_INTERRUPTED, 'El envío se interrumpió antes de llamar a WhatsApp; no salió.');

                continue;
            }

            $message = $d->whatsapp_message_id ? WhatsAppMessage::find($d->whatsapp_message_id) : null;
            $wamid = $message?->wamid;

            $updated = WorkOrderReportDelivery::withoutGlobalScope('store')
                ->whereKey($d->id)
                ->where('status', WorkOrderReportDelivery::QUEUED)
                ->whereNotNull('attempted_at')
                ->whereNull('responded_at')
                ->update($wamid
                    ? ['status' => WorkOrderReportDelivery::SENT, 'wamid' => $wamid, 'updated_at' => now()]
                    : ['status' => WorkOrderReportDelivery::UNKNOWN, 'error_code' => WorkOrderReportDelivery::ERROR_NO_RESPONSE, 'error' => 'Sin confirmación de WhatsApp: puede que el cliente ya lo tenga.', 'updated_at' => now()]);

            if ($updated && $message && ($next = DeliveryStatus::next($message->delivery_status, $wamid ? DeliveryStatus::SENT : DeliveryStatus::UNKNOWN, (bool) $wamid))) {
                $message->update(['delivery_status' => $next]);
            }
        }
    }

    private static function closeQueued(WorkOrderReportDelivery $d, string $code, string $error): void
    {
        WorkOrderReportDelivery::withoutGlobalScope('store')
            ->whereKey($d->id)
            ->where('status', WorkOrderReportDelivery::QUEUED)
            ->whereNull('attempted_at')
            ->update(['status' => WorkOrderReportDelivery::FAILED, 'error_code' => $code, 'error' => $error, 'updated_at' => now()]);
    }

    /** Dato de correlación del webhook: wrd:{id}:{hmac}. */
    public static function callbackData(int $deliveryId): string
    {
        return self::CALLBACK_PREFIX . $deliveryId . ':' . self::callbackSignature($deliveryId);
    }

    /** Id de la entrega si el dato de correlación es válido; null si no. */
    public static function parseCallbackData(?string $data): ?int
    {
        if (!$data || !preg_match('/^wrd:(\d+):([a-f0-9]{12})$/', $data, $m)) {
            return null;
        }

        return hash_equals(self::callbackSignature((int) $m[1]), $m[2]) ? (int) $m[1] : null;
    }

    private static function callbackSignature(int $deliveryId): string
    {
        return substr(hash_hmac('sha256', self::CALLBACK_PREFIX . $deliveryId, (string) config('app.key')), 0, 12);
    }

    /**
     * Estado reportado por Meta (webhook) para un informe. Correlación:
     * 1) por WAMID; 2) si no hay, por biz_opaque_callback_data (firmado),
     * comprobando destinatario y que no contradiga un WAMID ya guardado.
     * Sin correlación: no se cambia nada. Las transiciones siguen
     * App\Support\DeliveryStatus (sin retrocesos).
     */
    public static function applyDeliveryStatus(string $wamid, string $status, ?array $errors = null, ?string $callbackData = null, ?string $recipientId = null): void
    {
        $targets = WorkOrderReportDelivery::withoutGlobalScope('store')->where('wamid', $wamid)->get(['id', 'work_order_id']);

        if ($targets->isEmpty() && $callbackData !== null && str_starts_with($callbackData, self::CALLBACK_PREFIX)) {
            $delivery = ($id = self::parseCallbackData($callbackData)) ? WorkOrderReportDelivery::withoutGlobalScope('store')->find($id) : null;

            if (!$delivery) {
                Log::warning('REPORT_STATUS_UNMATCHED', ['wamid' => $wamid, 'status' => $status]);

                return;
            }

            if (($recipientId !== null && Phone::reportRecipient($recipientId) !== Phone::reportRecipient($delivery->recipient_phone))
                || (filled($delivery->wamid) && $delivery->wamid !== $wamid)) {
                Log::warning('REPORT_STATUS_MISMATCH', ['delivery_id' => $delivery->id, 'wamid' => $wamid, 'status' => $status]);

                return;
            }

            $targets = collect([$delivery]);
        }

        foreach ($targets as $target) {
            $orderId = $target->work_order_id;
            $deliveryId = $target->id;

            DB::transaction(function () use ($orderId, $deliveryId, $wamid, $status, $errors) {
                // Orden de bloqueo común: orden → entrega.
                WorkOrder::withoutGlobalScope('store')->lockForUpdate()->find($orderId);
                $d = WorkOrderReportDelivery::withoutGlobalScope('store')->lockForUpdate()->find($deliveryId);

                // Un failed sin WAMID es un fallo local definitivo: ningún webhook lo cambia.
                $accepted = $d->status !== WorkOrderReportDelivery::FAILED || filled($d->wamid);
                $next = DeliveryStatus::next($d->status, $status, $accepted);

                if (!$accepted) {
                    Log::warning('REPORT_STATUS_IGNORED', ['delivery_id' => $d->id, 'status' => $status, 'reason' => 'local_failure']);

                    return;
                }

                if (blank($d->wamid)) {
                    $d->wamid = $wamid;

                    if ($d->whatsapp_message_id) {
                        WhatsAppMessage::whereKey($d->whatsapp_message_id)->whereNull('wamid')->update(['wamid' => $wamid]);
                    }
                }

                if ($next) {
                    $d->status = $next === DeliveryStatus::UNKNOWN ? WorkOrderReportDelivery::UNKNOWN : $next;

                    if ($next === DeliveryStatus::FAILED) {
                        $d->error_code = WorkOrderReportDelivery::ERROR_META_FAILED;
                        $d->error = mb_strimwidth((string) ($errors[0]['title'] ?? $errors[0]['code'] ?? 'Fallo reportado por Meta'), 0, 250);
                    }
                }

                $d->save();
                self::syncReportStatus($d->work_order_id);
            });
        }
    }
}
