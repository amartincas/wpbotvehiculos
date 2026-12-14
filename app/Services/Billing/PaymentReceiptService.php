<?php

namespace App\Services\Billing;

use App\Models\Contact;
use App\Models\PaymentReceipt;
use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Admin\AdminActionException;
use App\Services\Admin\AuditedWrite;
use App\Services\Registration\RegistrantNotificationService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Comprobantes de pago (evidencia). Recibir uno NO crea ni valida pagos ni
 * activa talleres: el superadmin registra el pago desde el comprobante con
 * SubscriptionService::recordPayment (que lo vincula) o lo rechaza aquí
 * (con aviso al responsable, que incluye el motivo). El responsable no
 * puede rechazar ni modificar comprobantes: por WhatsApp solo los envía.
 * Todo queda en la auditoría del taller.
 */
class PaymentReceiptService
{
    /** MIME permitidos (detectados en el contenido del archivo) => tipo. */
    public const ALLOWED_MIME = [
        'image/jpeg' => 'image',
        'image/png' => 'image',
        'image/webp' => 'image',
        'application/pdf' => 'document',
    ];

    /** Extensión con la que se guarda cada tipo permitido. */
    public const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    public const MAX_BYTES = 10 * 1024 * 1024;

    /** Comprobantes pendientes por taller: más allá se pide esperar la revisión. */
    public const MAX_PENDING_PER_STORE = 5;

    public const DIRECTORY = 'payment_receipts';

    /** Ruta válida de un comprobante en el disco privado (la genera downloadMedia). */
    public const PATH_PATTERN = '#^payment_receipts/[A-Za-z0-9_-]{1,128}\.(jpg|png|webp|pdf)$#';

    /** El motivo de rechazo se envía al responsable por WhatsApp. */
    public const MAX_REJECTION_REASON = 500;

    /**
     * Talleres a los que ESTE remitente puede enviar comprobantes: los que
     * registró él mismo por WhatsApp y siguen en trámite (pendientes, sin
     * rechazo). El taller lo decide el backend, nunca el mensaje.
     *
     * @return Collection<int, Store>
     */
    public function eligibleStores(string $phone): Collection
    {
        return Store::where('status', Store::STATUS_PENDING)
            ->where(fn ($q) => $q->whereNull('review_decision')->orWhere('review_decision', Store::REVIEW_APPROVED))
            ->registeredByPhone($phone)
            ->with('registeredBy')
            ->get();
    }

    public function pendingCount(Store $store): int
    {
        return $store->paymentReceipts()->where('status', PaymentReceipt::STATUS_PENDING)->count();
    }

    /** Registra el comprobante ya descargado (archivo validado por quien llama). */
    public function receive(Store $store, Contact $contact, string $wamid, string $mimeType, string $path, int $size): PaymentReceipt
    {
        return AuditedWrite::run(AuditedWrite::PAYMENT, fn () => DB::transaction(function () use ($store, $contact, $wamid, $mimeType, $path, $size) {
            $receipt = PaymentReceipt::create([
                'store_id' => $store->id,
                'contact_id' => $contact->id,
                'sender_phone' => $contact->phone,
                'wamid' => $wamid,
                'media_type' => self::ALLOWED_MIME[$mimeType],
                'mime_type' => $mimeType,
                'path' => $path,
                'size_bytes' => $size,
            ]);

            StoreAuditEvent::record($store->id, StoreAuditEvent::SUBJECT_RECEIPT, $receipt->id, StoreAuditEvent::RECEIPT_RECEIVED,
                null, $receipt->auditSnapshot(), null, null, StoreAuditEvent::SOURCE_WHATSAPP_REGISTRATION);

            return $receipt;
        }));
    }

    public function reject(PaymentReceipt $receipt, User $actor, ?string $reason): PaymentReceipt
    {
        $reason = trim((string) $reason);

        if ($reason === '') {
            throw new AdminActionException('Indique el motivo del rechazo del comprobante.');
        }

        if (mb_strlen($reason) > self::MAX_REJECTION_REASON) {
            throw new AdminActionException('El motivo admite hasta ' . self::MAX_REJECTION_REASON . ' caracteres.');
        }

        AuditedWrite::run(AuditedWrite::PAYMENT, fn () => DB::transaction(function () use ($receipt, $actor, $reason) {
            $locked = PaymentReceipt::whereKey($receipt->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->isPending()) {
                throw new AdminActionException('Solo se rechaza un comprobante pendiente.');
            }

            $before = $locked->auditSnapshot();
            $locked->forceFill([
                'status' => PaymentReceipt::STATUS_REJECTED,
                'rejection_reason' => $reason,
                'reviewed_by_user_id' => $actor->id,
                'reviewed_at' => now(),
            ])->save();

            StoreAuditEvent::record($locked->store_id, StoreAuditEvent::SUBJECT_RECEIPT, $locked->id, StoreAuditEvent::RECEIPT_REJECTED,
                $before, $locked->auditSnapshot(), $reason, $actor);
        }));

        $receipt->refresh();

        // Aviso al responsable con el motivo, tras el commit (descartado si
        // una transacción externa se revierte). Su fallo no revierte el rechazo.
        DB::afterCommit(fn () => app(RegistrantNotificationService::class)->queueReceiptRejected($receipt));

        return $receipt;
    }

    /**
     * Para recordPayment, DENTRO de su transacción: el comprobante debe ser
     * de ese taller y seguir pendiente.
     *
     * @throws AdminActionException
     */
    public function lockPendingFor(Store $store, int $receiptId): PaymentReceipt
    {
        $receipt = PaymentReceipt::whereKey($receiptId)->lockForUpdate()->first();

        if ($receipt === null || $receipt->store_id !== $store->id) {
            throw new AdminActionException('El comprobante no pertenece a este taller.');
        }

        if (! $receipt->isPending()) {
            throw new AdminActionException('El comprobante ya fue revisado (vinculado a un pago o rechazado).');
        }

        return $receipt;
    }

    /** Vincula el comprobante al pago recién registrado (misma transacción). */
    public function markLinked(PaymentReceipt $receipt, SubscriptionPayment $payment, User $actor): void
    {
        $receipt->forceFill([
            'status' => PaymentReceipt::STATUS_LINKED,
            'subscription_payment_id' => $payment->id,
            'reviewed_by_user_id' => $actor->id,
            'reviewed_at' => now(),
        ])->save();
    }
}
