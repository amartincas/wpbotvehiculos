<?php

namespace App\Services\Workshop;

use App\Jobs\PruneWorkOrderPhotos;
use App\Models\StoreManager;
use App\Models\WhatsAppMessage;
use App\Models\WorkOrderPhoto;
use App\Services\Billing\PaymentReceiptIntake;
use App\Services\Billing\PaymentReceiptService;
use App\Services\Conversations\ConversationContext;
use App\Services\Identity\IdentityService;
use App\Services\WhatsAppService;
use App\Support\LogContext;
use App\Support\Phone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Recepción (sin IA) de imágenes enviadas por el personal de un taller.
 *
 * Enrutamiento (ProcessWhatsAppMessage, antes de la IA):
 * - Remitente SIN talleres operables → comprobantes de pago, exactamente
 *   como antes (PaymentReceiptIntake).
 * - Remitente con taller operable y SIN taller en registro → foto de
 *   vehículo: sigue la resolución de contexto existente y se recibe en el
 *   taller del contexto (receive()).
 * - Remitente con las dos cosas → se pregunta con botones si es
 *   comprobante de pago o foto de vehículo (nunca se adivina).
 *
 * Ninguna imagen del personal se descarta en silencio: cada caso responde
 * qué pasó y qué hacer. Un reintento del mismo mensaje (WAMID) no duplica
 * la foto ni la respuesta.
 */
class WorkOrderPhotoIntake
{
    public const STORED = 'stored';
    public const DUPLICATE = 'duplicate';
    public const UNSUPPORTED = 'unsupported';
    public const TOO_LARGE = 'too_large';
    public const DOWNLOAD_FAILED = 'download_failed';
    public const STORE_FAILED = 'store_failed';
    public const INVALID = 'invalid';

    public const REPLIES = [
        self::UNSUPPORTED => 'Ese archivo no se guardó: en las órdenes solo puedo guardar fotos JPG, PNG o WEBP. Envía la foto como imagen.',
        self::TOO_LARGE => 'Esa foto no se guardó porque supera el tamaño máximo. Envíala de nuevo como imagen normal (no como documento).',
        self::DOWNLOAD_FAILED => 'No pude descargar la foto y no se guardó. Envíala de nuevo en unos minutos.',
        self::STORE_FAILED => 'No pude guardar la foto. Envíala de nuevo en unos minutos.',
        self::INVALID => 'No pude leer esa imagen y no se guardó. Envíala de nuevo.',
    ];

    /** Minutos que se recuerda una imagen mientras se pregunta si es comprobante o foto. */
    public const CHOICE_TTL_MINUTES = 30;

    public function __construct(
        private readonly IdentityService $identity,
        private readonly PaymentReceiptService $receipts,
        private readonly WorkOrderPhotoService $photos,
    ) {}

    /** ¿La imagen de este remitente se atiende como foto de vehículo (y no como comprobante)? */
    public function claims(string $from): bool
    {
        return $this->identity->resolve($from)->operableWorkshops()->isNotEmpty();
    }

    /** El remitente también tiene un taller en registro: la imagen puede ser un comprobante. */
    public function mayBeReceipt(string $from): bool
    {
        return $this->receipts->eligibleStores($from)->isNotEmpty();
    }

    /**
     * Pregunta si la imagen es comprobante de pago o foto de vehículo. La
     * imagen se recuerda unos minutos (solo metadatos de Meta, sin descargar).
     */
    public function askKind(string $from, string $type, ?string $mediaId, ?string $mimeType, ?string $wamid, ?string $caption): void
    {
        if (blank($mediaId) || blank($wamid)) {
            WhatsAppService::sendMessage($from, self::REPLIES[self::INVALID]);

            return;
        }

        // Reintento del mismo mensaje: ya se preguntó.
        if (!Cache::add("wop-choice-wamid:{$wamid}", true, now()->addMinutes(self::CHOICE_TTL_MINUTES))) {
            return;
        }

        $token = Str::lower(Str::random(16));
        Cache::put("wop-choice:{$token}", [
            'from' => Phone::normalize($from), 'type' => $type, 'media_id' => $mediaId,
            'mime' => $mimeType, 'wamid' => $wamid, 'caption' => $caption,
        ], now()->addMinutes(self::CHOICE_TTL_MINUTES));

        WhatsAppService::sendButtons($from, '📎 Recibí una imagen. ¿Qué es? Elige una opción para guardarla en el lugar correcto.', [
            WorkOrderPhotoHandler::PREFIX . "c:{$token}:r" => 'Comprobante de pago',
            WorkOrderPhotoHandler::PREFIX . "c:{$token}:p" => 'Foto de vehículo',
        ]);
    }

    /** Recupera (y consume) la imagen recordada por askKind() para el mismo remitente. */
    public function pullChoice(string $token, string $from): ?array
    {
        $data = Cache::get("wop-choice:{$token}");

        if (!is_array($data) || $data['from'] !== Phone::normalize($from)) {
            return null;
        }

        Cache::forget("wop-choice:{$token}");

        return $data;
    }

    /** Comprobante de pago (flujo existente, sin cambios). */
    public function receiveAsReceipt(string $from, string $type, ?string $mediaId, ?string $mimeType, ?string $wamid): string
    {
        return app(PaymentReceiptIntake::class)->handle($from, $type, $mediaId, $mimeType, $wamid);
    }

    /**
     * Recibe una imagen en el taller del contexto YA autorizado: descarga al
     * disco privado, valida tipo real y tamaño, registra la foto pendiente y
     * envía la propuesta de asociación (botones). No asocia nada.
     */
    public function receive(ConversationContext $context, string $from, string $type, ?string $mediaId, ?string $mimeType, ?string $wamid, ?string $caption): string
    {
        $manager = StoreManager::with('store')
            ->where('store_id', $context->storeId)
            ->where('phone', Phone::normalize($from))
            ->where('is_active', true)
            ->first();

        if (!$manager || !$manager->store) {
            Log::warning('WORKSHOP_PHOTO_REJECTED', ['message_id' => $wamid, 'reason' => 'not_authorized']);
            WhatsAppService::sendMessage($from, 'No pude guardar la imagen: tu número ya no está autorizado en este taller.');

            return self::INVALID;
        }

        if (blank($mediaId) || blank($wamid) || !preg_match(WhatsAppService::MEDIA_ID_PATTERN, (string) $mediaId)) {
            return $this->answer(self::INVALID, $context, $from, $wamid);
        }

        // Reintento del webhook (mismo WAMID): ya se atendió; sin respuesta repetida.
        if (WorkOrderPhoto::withoutGlobalScope('store')->where('wamid', $wamid)->exists()) {
            Log::info('WORKSHOP_PHOTO_IGNORED', ['message_id' => $wamid, 'reason' => self::DUPLICATE]);

            return self::DUPLICATE;
        }

        $this->save($context, $from, 'user', '📷 [Foto]' . (filled($caption) ? ' ' . trim($caption) : ''));

        $declared = $this->baseMime($mimeType);

        if ($declared !== null && !isset(WorkOrderPhotoService::ALLOWED_MIME[$declared])) {
            return $this->answer(self::UNSUPPORTED, $context, $from, $wamid);
        }

        $directory = WorkOrderPhotoService::directory($manager->store);
        $path = WhatsAppService::downloadMedia($mediaId, $declared, $directory);

        if ($path === null) {
            return $this->answer(self::DOWNLOAD_FAILED, $context, $from, $wamid);
        }

        $disk = Storage::disk('local');

        try {
            $size = (int) $disk->size($path);
            $detected = $this->baseMime($disk->mimeType($path) ?: null);
        } catch (\Throwable $e) {
            Log::error('WORKSHOP_PHOTO_READ_FAILED', ['message_id' => $wamid, ...LogContext::exception($e)]);
            $disk->delete($path);

            return $this->answer(self::STORE_FAILED, $context, $from, $wamid);
        }

        if ($detected === null || !isset(WorkOrderPhotoService::ALLOWED_MIME[$detected])) {
            $disk->delete($path);

            return $this->answer(self::UNSUPPORTED, $context, $from, $wamid);
        }

        if ($size <= 0 || $size > WorkOrderPhotoService::maxBytes()) {
            $disk->delete($path);

            return $this->answer(self::TOO_LARGE, $context, $from, $wamid);
        }

        // Nombre final: id de Meta + extensión del tipo REAL.
        $final = $directory . '/' . pathinfo($path, PATHINFO_FILENAME) . '.' . WorkOrderPhotoService::ALLOWED_MIME[$detected];

        if ($final !== $path && !$disk->move($path, $final)) {
            $disk->delete($path);
            Log::error('WORKSHOP_PHOTO_STORE_FAILED', ['message_id' => $wamid, 'store_id' => $manager->store_id, 'step' => 'move']);

            return $this->answer(self::STORE_FAILED, $context, $from, $wamid);
        }

        try {
            $received = $this->photos->receive($manager->store, $manager, $manager->phone, $wamid, $mediaId, $caption, $detected, $size, $final);
        } catch (UniqueConstraintViolationException) {
            // Reintento simultáneo del mismo mensaje: el otro ya la registró
            // (mismo archivo, por eso no se borra).
            Log::info('WORKSHOP_PHOTO_IGNORED', ['message_id' => $wamid, 'reason' => self::DUPLICATE]);

            return self::DUPLICATE;
        } catch (\Throwable $e) {
            $disk->delete($final);
            Log::error('WORKSHOP_PHOTO_STORE_FAILED', ['message_id' => $wamid, 'store_id' => $manager->store_id, 'step' => 'database', ...LogContext::exception($e)]);

            return $this->answer(self::STORE_FAILED, $context, $from, $wamid);
        }

        $photo = $received['photo'];
        Log::info('WORKSHOP_PHOTO_STORED', ['message_id' => $wamid, 'store_id' => $manager->store_id, 'photo_id' => $photo->id, 'batch_id' => $photo->batch_id, 'has_plate' => $photo->plate !== null]);

        app(WorkOrderPhotoHandler::class)->prompt($photo, $from, WorkOrderPhotoService::SCOPE_BATCH, $received['ambiguous_plate'] ? 'ambiguous' : null);

        PruneWorkOrderPhotos::dispatchIfDue();

        return self::STORED;
    }

    private function baseMime(?string $mime): ?string
    {
        $mime = strtolower(trim(explode(';', (string) $mime)[0]));

        return $mime === '' ? null : $mime;
    }

    private function answer(string $outcome, ConversationContext $context, string $from, ?string $wamid): string
    {
        Log::info('WORKSHOP_PHOTO_NOT_STORED', ['message_id' => $wamid, 'store_id' => $context->storeId, 'reason' => $outcome]);
        WhatsAppService::sendMessage($from, self::REPLIES[$outcome], $this->save($context, $from, 'assistant', self::REPLIES[$outcome])->id);

        return $outcome;
    }

    private function save(ConversationContext $context, string $phone, string $role, string $content): WhatsAppMessage
    {
        return WhatsAppMessage::create([...$context->attributes(), 'customer_phone' => $phone, 'role' => $role, 'content' => $content]);
    }
}
