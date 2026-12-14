<?php

namespace App\Services\Registration;

use App\Jobs\SendRegistrantNotification;
use App\Models\PaymentReceipt;
use App\Models\RegistrantNotification;
use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\WhatsAppTemplate;
use App\Services\Billing\PaymentReceiptService;
use App\Services\Billing\SubscriptionService;
use App\Services\Conversations\ConversationContext;
use App\Services\WhatsAppService;
use App\Support\LogContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Avisos al responsable del taller con estado, intentos y último error
 * (tabla registrant_notifications), entregados por RegistrantNotifier
 * (texto libre en la ventana de 24 h; si no, plantilla Utility aprobada).
 *
 * - Idempotencia: un aviso por hecho (dedupe_key único). Cada intento
 *   "toma" el aviso con un UPDATE condicional (pending → sending): dos
 *   workers nunca envían el mismo aviso.
 * - Reintentos: solo si Meta respondió sin aceptar el mensaje por una causa
 *   temporal (WhatsAppService::FAILURE_RETRYABLE), hasta MAX_ATTEMPTS, con
 *   espera creciente y un job nuevo por intento.
 * - Sin reintento: rechazo definitivo de Meta, sin ventana ni plantilla
 *   (failed) o resultado incierto (uncertain: timeout, 5xx sin error de
 *   Meta, error interno), porque el mensaje pudo haberse entregado.
 * - Nunca lanza hacia quien activó o rechazó: el hecho ya está confirmado.
 */
class RegistrantNotificationService
{
    public const MAX_ATTEMPTS = 4;

    /** Espera en segundos tras el intento N fallido por causa temporal. */
    public const BACKOFF = [1 => 60, 2 => 300, 3 => 900];

    /** Campos del parameters_map de la plantilla de comprobante rechazado. */
    public const RECEIPT_REJECTED_FIELDS = ['person_name', 'store_name', 'receipt_date', 'reason'];

    /** Texto sugerido para crear la plantilla Utility en Meta (trámite manual). */
    public const RECEIPT_REJECTED_SUGGESTED_BODY = 'Hola {{1}}, revisamos el comprobante de pago que enviaste el {{2}} para el taller {{3}} y no fue aceptado. Motivo: {{4}}. Responde a este mensaje si tienes dudas.';

    private const AUDIT = [
        RegistrantNotification::KIND_WORKSHOP_ACTIVATED => [StoreAuditEvent::SUBJECT_STORE, StoreAuditEvent::STORE_ACTIVATION_NOTIFIED],
        RegistrantNotification::KIND_RECEIPT_REJECTED => [StoreAuditEvent::SUBJECT_RECEIPT, StoreAuditEvent::RECEIPT_REJECTION_NOTIFIED],
    ];

    public function __construct(private readonly RegistrantNotifier $registrant) {}

    /**
     * Registra el aviso (una sola vez por $dedupeKey) y programa el primer
     * intento. Devuelve null si ese aviso ya existía.
     *
     * @param  array<string, mixed>  $payload  datos congelados del mensaje
     */
    public function queue(Store $store, string $kind, string $dedupeKey, array $payload): ?RegistrantNotification
    {
        try {
            $notification = RegistrantNotification::create([
                'store_id' => $store->id,
                'kind' => $kind,
                'dedupe_key' => $dedupeKey,
                'payload' => $payload,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        SendRegistrantNotification::dispatch($notification->id);

        return $notification->fresh();
    }

    /**
     * Aviso de comprobante rechazado (tras el commit del rechazo). Nunca
     * lanza: el rechazo ya quedó registrado.
     */
    public function queueReceiptRejected(PaymentReceipt $receipt): ?RegistrantNotification
    {
        try {
            $store = $receipt->store()->first();
            $contact = $store ? $this->registrant->recipient($store) : null;

            if ($store === null || $contact === null || $receipt->status !== PaymentReceipt::STATUS_REJECTED) {
                return null;
            }

            return $this->queue($store, RegistrantNotification::KIND_RECEIPT_REJECTED, "payment_receipt_rejected:{$receipt->id}", [
                'receipt_id' => $receipt->id,
                'person_name' => (string) $contact->name,
                'store_name' => (string) $store->name,
                'receipt_date' => $receipt->created_at->copy()->setTimezone(SubscriptionService::billingTimezone())->format('d/m/Y'),
                'reason' => (string) $receipt->rejection_reason,
                'can_resend' => app(PaymentReceiptService::class)->eligibleStores($contact->phone)->contains('id', $store->id),
            ]);
        } catch (\Throwable $e) {
            Log::error('REGISTRANT_NOTIFICATION_QUEUE_FAILED', ['receipt_id' => $receipt->id, ...LogContext::exception($e)]);

            return null;
        }
    }

    /** Un intento de entrega (lo ejecuta SendRegistrantNotification). */
    public function attempt(int $id): ?RegistrantNotification
    {
        $now = now();
        $claimed = RegistrantNotification::whereKey($id)
            ->where('status', RegistrantNotification::STATUS_PENDING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
            ->update([
                'status' => RegistrantNotification::STATUS_SENDING,
                'attempts' => DB::raw('attempts + 1'),
                'last_attempt_at' => $now,
                'next_attempt_at' => null,
                'updated_at' => $now,
            ]);

        $notification = RegistrantNotification::with('store')->find($id);

        if ($claimed === 0 || $notification === null) {
            return $notification;
        }

        try {
            $outcome = $this->deliver($notification);
        } catch (\Throwable $e) {
            Log::error('REGISTRANT_NOTIFICATION_ERROR', ['notification_id' => $id, ...LogContext::exception($e)]);

            return $this->finish($notification, RegistrantNotification::STATUS_UNCERTAIN, RegistrantNotifier::SEND_FAILED,
                'Error interno durante el envío (' . class_basename($e) . '). No se reintenta: el mensaje pudo haber salido.');
        }

        if (RegistrantNotifier::wasSent($outcome)) {
            return $this->finish($notification, RegistrantNotification::STATUS_SENT, $outcome, null);
        }

        if ($outcome === RegistrantNotifier::TEMPLATE_UNAVAILABLE) {
            return $this->finish($notification, RegistrantNotification::STATUS_FAILED, $outcome,
                'Fuera de la ventana de 24 h y sin plantilla Utility aprobada para este aviso.');
        }

        if ($outcome !== RegistrantNotifier::SEND_FAILED) {
            return $this->finish($notification, RegistrantNotification::STATUS_FAILED, $outcome, 'El taller no tiene responsable registrado por WhatsApp.');
        }

        $failure = $this->registrant->lastFailure ?? ['kind' => WhatsAppService::FAILURE_UNCERTAIN, 'detail' => 'Fallo de envío sin detalle.'];

        return match ($failure['kind']) {
            WhatsAppService::FAILURE_RETRYABLE => $notification->attempts < self::MAX_ATTEMPTS
                ? $this->scheduleRetry($notification, $failure['detail'])
                : $this->finish($notification, RegistrantNotification::STATUS_FAILED, $outcome, "Fallo temporal de Meta: {$failure['detail']} Intentos agotados."),
            WhatsAppService::FAILURE_PERMANENT => $this->finish($notification, RegistrantNotification::STATUS_FAILED, $outcome, "Meta rechazó el envío: {$failure['detail']}"),
            default => $this->finish($notification, RegistrantNotification::STATUS_UNCERTAIN, $outcome,
                "Sin confirmación de Meta: {$failure['detail']} No se reintenta: el mensaje pudo haber salido."),
        };
    }

    public static function receiptRejectedText(array $payload): string
    {
        return "❌ Revisamos el comprobante de pago que enviaste el {$payload['receipt_date']} para el taller «{$payload['store_name']}» y no fue aceptado.\n"
            . "Motivo: {$payload['reason']}\n"
            . (($payload['can_resend'] ?? false)
                ? 'Puedes enviar un nuevo comprobante por aquí, como foto o PDF.'
                : 'Si tienes dudas, responde a este mensaje.');
    }

    private function deliver(RegistrantNotification $notification): string
    {
        $store = $notification->store;
        $payload = $notification->payload;

        return match ($notification->kind) {
            RegistrantNotification::KIND_WORKSHOP_ACTIVATED => $this->registrant->deliver(
                $store,
                ConversationContext::workshop($store),
                WorkshopActivationNotifier::freeText($store, $payload['valid_until']),
                WhatsAppTemplate::PURPOSE_WORKSHOP_ACTIVATED,
                $payload,
            ),
            RegistrantNotification::KIND_RECEIPT_REJECTED => $this->registrant->deliver(
                $store,
                ConversationContext::guest(),
                self::receiptRejectedText($payload),
                WhatsAppTemplate::PURPOSE_RECEIPT_REJECTED,
                $payload,
            ),
        };
    }

    private function scheduleRetry(RegistrantNotification $notification, string $detail): RegistrantNotification
    {
        $next = now()->addSeconds(self::BACKOFF[$notification->attempts] ?? max(self::BACKOFF));

        $notification->forceFill([
            'status' => RegistrantNotification::STATUS_PENDING,
            'outcome' => RegistrantNotifier::SEND_FAILED,
            'last_error' => "Fallo temporal de Meta: {$detail} Reintento programado.",
            'next_attempt_at' => $next,
            'whatsapp_message_id' => $this->registrant->lastMessageId ?? $notification->whatsapp_message_id,
        ])->save();

        Log::warning('REGISTRANT_NOTIFICATION_RETRY', [
            'notification_id' => $notification->id,
            'kind' => $notification->kind,
            'attempts' => $notification->attempts,
        ]);

        SendRegistrantNotification::dispatch($notification->id)->delay($next);

        return $notification;
    }

    private function finish(RegistrantNotification $notification, string $status, string $outcome, ?string $error): RegistrantNotification
    {
        $notification->forceFill([
            'status' => $status,
            'outcome' => $outcome,
            'last_error' => $error === null ? null : mb_substr($error, 0, 255),
            'whatsapp_message_id' => $this->registrant->lastMessageId ?? $notification->whatsapp_message_id,
            'sent_at' => $status === RegistrantNotification::STATUS_SENT ? now() : null,
        ])->save();

        [$subject, $action] = self::AUDIT[$notification->kind];
        $subjectId = $notification->kind === RegistrantNotification::KIND_RECEIPT_REJECTED
            ? (int) $notification->payload['receipt_id']
            : $notification->store_id;

        StoreAuditEvent::record($notification->store_id, $subject, $subjectId, $action, null, array_filter([
            'notification_id' => $notification->id,
            'trigger_event_id' => $notification->payload['trigger_event_id'] ?? null,
            'outcome' => $outcome,
            'status' => $status,
            'attempts' => $notification->attempts,
        ], fn ($value) => $value !== null), null, null, StoreAuditEvent::SOURCE_SYSTEM);

        $context = ['notification_id' => $notification->id, 'kind' => $notification->kind, 'store_id' => $notification->store_id, 'status' => $status, 'attempts' => $notification->attempts];
        $status === RegistrantNotification::STATUS_SENT
            ? Log::info('REGISTRANT_NOTIFICATION_SENT', $context)
            : Log::warning('REGISTRANT_NOTIFICATION_NOT_DELIVERED', $context);

        return $notification;
    }
}
