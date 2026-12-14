<?php

namespace App\Services\Billing;

use App\Models\PaymentReceipt;
use App\Models\Store;
use App\Models\WhatsAppMessage;
use App\Services\Conversations\ConversationContext;
use App\Services\Notifications\SuperAdminNotifier;
use App\Services\WhatsAppService;
use App\Support\LogContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Recepción por WhatsApp (sin IA) de imágenes y documentos como comprobante
 * de pago del taller en registro del REMITENTE.
 *
 * - El taller lo decide el backend: el único taller en trámite que registró
 *   ese número (PaymentReceiptService::eligibleStores). Un número sin taller
 *   en trámite no puede asociar archivos a ningún taller: el mensaje se
 *   ignora como antes (sin respuesta).
 * - El archivo se descarga al disco privado y se valida por su CONTENIDO
 *   (JPG, PNG, WEBP o PDF; hasta 10 MB).
 * - Idempotente por WAMID. No valida pagos ni activa talleres.
 */
class PaymentReceiptIntake
{
    public const TYPES = ['image', 'document'];

    public const STORED = 'stored';
    public const DUPLICATE = 'duplicate';
    public const NOT_ELIGIBLE = 'not_eligible';
    public const AMBIGUOUS = 'ambiguous';
    public const UNSUPPORTED = 'unsupported';
    public const TOO_LARGE = 'too_large';
    public const LIMIT_REACHED = 'limit_reached';
    public const DOWNLOAD_FAILED = 'download_failed';

    public const REPLIES = [
        self::AMBIGUOUS => 'Tienes más de una solicitud de taller en trámite y no puedo saber a cuál corresponde el comprobante. El equipo de la plataforma te contactará.',
        self::UNSUPPORTED => 'Solo puedo recibir el comprobante como foto (JPG, PNG o WEBP) o como PDF.',
        self::TOO_LARGE => 'El archivo supera el tamaño máximo (10 MB). Envía una foto o un PDF más liviano.',
        self::LIMIT_REACHED => 'Ya tienes comprobantes pendientes de revisión para este taller. Espera a que el equipo los revise antes de enviar otro.',
        self::DOWNLOAD_FAILED => 'No pude descargar el archivo. Intenta enviarlo de nuevo en unos minutos.',
    ];

    public function __construct(
        private readonly PaymentReceiptService $receipts,
        private readonly SuperAdminNotifier $notifier,
    ) {}

    public static function handles(?string $messageType): bool
    {
        return in_array($messageType, self::TYPES, true);
    }

    public function handle(string $from, string $type, ?string $mediaId, ?string $mimeType, ?string $wamid): string
    {
        if (blank($mediaId) || blank($wamid)) {
            return $this->ignore(self::NOT_ELIGIBLE, $wamid, $type);
        }

        if (PaymentReceipt::where('wamid', $wamid)->exists()) {
            return $this->ignore(self::DUPLICATE, $wamid, $type);
        }

        $stores = $this->receipts->eligibleStores($from);

        if ($stores->isEmpty()) {
            return $this->ignore(self::NOT_ELIGIBLE, $wamid, $type);
        }

        $context = ConversationContext::guest();
        $this->save($context, $from, 'user', $type === 'image' ? '📎 [Imagen: comprobante de pago]' : '📎 [Documento: comprobante de pago]');

        if ($stores->count() > 1) {
            return $this->answer(self::AMBIGUOUS, $context, $from, $wamid);
        }

        /** @var Store $store */
        $store = $stores->first();
        $declared = $this->baseMime($mimeType);

        if ($declared !== null && ! isset(PaymentReceiptService::ALLOWED_MIME[$declared])) {
            return $this->answer(self::UNSUPPORTED, $context, $from, $wamid, $store);
        }

        if ($this->receipts->pendingCount($store) >= PaymentReceiptService::MAX_PENDING_PER_STORE) {
            return $this->answer(self::LIMIT_REACHED, $context, $from, $wamid, $store);
        }

        $path = WhatsAppService::downloadMedia($mediaId, $declared, PaymentReceiptService::DIRECTORY);

        if ($path === null) {
            return $this->answer(self::DOWNLOAD_FAILED, $context, $from, $wamid, $store);
        }

        $disk = Storage::disk('local');

        $size = (int) $disk->size($path);
        $detected = $this->baseMime($disk->mimeType($path) ?: null);

        if ($detected === null || ! isset(PaymentReceiptService::ALLOWED_MIME[$detected])) {
            $disk->delete($path);

            return $this->answer(self::UNSUPPORTED, $context, $from, $wamid, $store);
        }

        if ($size <= 0 || $size > PaymentReceiptService::MAX_BYTES) {
            $disk->delete($path);

            return $this->answer(self::TOO_LARGE, $context, $from, $wamid, $store);
        }

        // Nombre final: id de Meta + extensión del tipo REAL (no la declarada).
        $final = PaymentReceiptService::DIRECTORY . '/' . pathinfo($path, PATHINFO_FILENAME) . '.' . PaymentReceiptService::EXTENSIONS[$detected];

        if ($final !== $path && ! $disk->move($path, $final)) {
            $disk->delete($path);
            Log::error('PAYMENT_RECEIPT_STORE_FAILED', ['message_id' => $wamid, 'store_id' => $store->id]);

            return $this->answer(self::DOWNLOAD_FAILED, $context, $from, $wamid, $store);
        }

        if (! preg_match(PaymentReceiptService::PATH_PATTERN, $final)) {
            $disk->delete($final);

            return $this->answer(self::UNSUPPORTED, $context, $from, $wamid, $store);
        }

        $path = $final;

        try {
            $receipt = $this->receipts->receive($store, $store->registeredBy, $wamid, $detected, $path, $size);
        } catch (UniqueConstraintViolationException) {
            // Reintento simultáneo del mismo mensaje: el otro ya lo registró
            // (mismo archivo, por eso no se borra).
            return $this->ignore(self::DUPLICATE, $wamid, $type);
        }

        Log::info('PAYMENT_RECEIPT_STORED', ['message_id' => $wamid, 'store_id' => $store->id, 'receipt_id' => $receipt->id]);

        $this->reply($context, $from, "🧾 Recibimos tu comprobante de pago para el taller «{$store->name}». El equipo lo revisará: "
            . 'el pago no se valida ni el taller se activa automáticamente. Te avisaremos por aquí cuando el taller esté activo.');
        $this->notifySuperAdmins($store, $receipt);

        return self::STORED;
    }

    private function baseMime(?string $mime): ?string
    {
        $mime = strtolower(trim(explode(';', (string) $mime)[0]));

        return $mime === '' ? null : $mime;
    }

    private function answer(string $outcome, ConversationContext $context, string $from, ?string $wamid, ?Store $store = null): string
    {
        Log::info('PAYMENT_RECEIPT_NOT_STORED', ['message_id' => $wamid, 'store_id' => $store?->id, 'reason' => $outcome]);
        $this->reply($context, $from, self::REPLIES[$outcome]);

        return $outcome;
    }

    private function ignore(string $outcome, ?string $wamid, string $type): string
    {
        Log::info('PAYMENT_RECEIPT_IGNORED', ['message_id' => $wamid, 'type' => $type, 'reason' => $outcome]);

        return $outcome;
    }

    private function notifySuperAdmins(Store $store, PaymentReceipt $receipt): void
    {
        try {
            $this->notifier->notify(implode("\n", [
                '🧾 *Comprobante de pago recibido*',
                "Taller: {$store->name} (#{$store->id})",
                "Comprobante #{$receipt->id}: revísalo en el panel, pestaña «Comprobantes» del taller.",
            ]));
        } catch (\Throwable $e) {
            Log::warning('PAYMENT_RECEIPT_NOTIFY_FAILED', ['store_id' => $store->id, ...LogContext::exception($e)]);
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
