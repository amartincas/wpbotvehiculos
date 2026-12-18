<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\WhatsAppMessage;
use App\Services\AI\Agent\ConversationAgent;
use App\Services\AI\OpenAIService;
use App\Services\AI\Providers\AIProviderException;
use App\Services\Conversations\ContextMenu;
use App\Services\Conversations\ContextResolution;
use App\Services\Conversations\ContextResolver;
use App\Services\Conversations\ConversationContext;
use App\Services\Conversations\InboundMessage;
use App\Services\WhatsAppService;
use App\Services\Billing\PaymentReceiptIntake;
use App\Services\Registration\RegistrationButtonHandler;
use App\Services\Workshop\WorkshopButtonHandler;
use App\Services\Workshop\WorkshopContactHandler;
use App\Services\Workshop\WorkOrderPhotoHandler;
use App\Services\Workshop\WorkOrderPhotoIntake;
use App\Support\LogContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Atiende un mensaje entrante al número central:
 * 1. límite por contacto,
 * 2. resolución del contexto en backend (taller / propietario / sin
 *    registro); con varios posibles y ninguno activo se pide selección y el
 *    mensaje queda en espera hasta elegir,
 * 3. respuesta del agente conversacional con el historial de ESE contexto.
 */
class ProcessWhatsAppMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Excepciones que escapan de handle() (p. ej. del middleware) antes de
     * dar el job por fallido. Deliberadamente NO hay $tries: cada liberación
     * de WithoutOverlapping o del límite por contacto cuenta como intento, y
     * con $tries = 3 un mensaje que esperó tres veces fallaba sin ejecutarse
     * nunca (cliente sin respuesta). La espera la acota retryUntil().
     * Los errores de procesamiento no se relanzan (evita respuestas y
     * mensajes duplicados).
     */
    public int $maxExceptions = 3;

    public const FALLBACK_REPLY = 'Lo siento, estoy experimentando dificultades técnicas. Por favor escríbeme de nuevo en unos minutos.';

    /**
     * Contactos compartidos (tipo `contacts`), ya acotados por
     * WorkshopContactHandler::sanitize(). Propiedad con valor por defecto
     * (no promovida) para que un job encolado antes de este cambio se
     * deserialice sin error.
     */
    public array $contacts = [];

    public function __construct(
        public string $from,
        public ?string $messageBody,
        public ?string $phoneId,
        public ?string $messageType = null,
        public ?string $mediaId = null,
        public ?string $replyId = null,
        public ?string $mimeType = null,
        array $contacts = [],
    ) {
        $this->contacts = $contacts;
    }

    /**
     * Un mensaje a la vez por teléfono (todos sus contextos): dos mensajes
     * casi simultáneos no leen el historial ni la sesión antes de que el otro
     * guarde su turno. releaseAfter() devuelve el segundo a la cola, no lo
     * descarta.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->overlapKey()))
                ->releaseAfter(5)
                ->expireAfter(120),
        ];
    }

    public function overlapKey(): string
    {
        return "whatsapp-message:{$this->from}";
    }

    /**
     * Plazo para atender el mensaje, contado desde que se despacha (Laravel
     * lo calcula al encolar). Mientras no venza, las esperas no lo hacen
     * fallar; vencido, el job falla y queda en failed_jobs (ver failed()).
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(max(1, (int) config('services.whatsapp.message_retry_minutes', 30)));
    }

    /**
     * Límite de consumo por contacto (teléfono). Si se excede, el job vuelve
     * a la cola hasta que haya cupo: el mensaje no se descarta ni se duplica
     * (es el mismo job; el WAMID ya quedó marcado en el webhook). Se evalúa
     * antes de resolver el contexto para que un mensaje diferido no altere la
     * sesión (selección o mensajes en espera) dos veces.
     *
     * @return bool true si el mensaje se difirió (no debe procesarse ahora)
     */
    private function deferIfContactRateLimited(): bool
    {
        $key = 'wa-contact-ai:' . $this->from;
        $max = max(1, (int) config('services.whatsapp.contact_rate_limit_max', 30));

        if (RateLimiter::tooManyAttempts($key, $max)) {
            $delay = max(1, RateLimiter::availableIn($key));

            Log::warning('WHATSAPP_CONTACT_RATE_LIMITED: mensaje diferido', [
                'message_id' => $this->phoneId,
                'delay_seconds' => $delay,
                'attempt' => $this->attempts(),
            ]);

            $this->release($delay);

            return true;
        }

        RateLimiter::hit($key, max(1, (int) config('services.whatsapp.contact_rate_limit_minutes', 1)) * 60);

        return false;
    }

    public function handle(ContextResolver $resolver, ConversationAgent $agent): void
    {
        $context = null;

        try {
            if ($this->deferIfContactRateLimited()) {
                return;
            }

            // Botones de aprobación / autorización del taller: acción
            // explícita, sin IA. El handler re-autoriza el contexto.
            if (WorkshopButtonHandler::handles($this->replyId)) {
                app(WorkshopButtonHandler::class)->handle($this->from, $this->replyId, $this->phoneId);

                return;
            }

            // Envío / reenvío deliberado del informe: sin IA, con clave de
            // idempotencia por botón. El handler re-autoriza al gestor.
            if (\App\Services\Workshop\WorkshopReportHandler::handles($this->replyId)) {
                app(\App\Services\Workshop\WorkshopReportHandler::class)->handle($this->from, $this->replyId, $this->phoneId);

                return;
            }

            // Finalización explícita de órdenes abiertas: sin IA. El handler
            // re-autoriza al gestor y vuelve a validar estado y revisión.
            if (\App\Services\Workshop\WorkOrderLifecycleHandler::handles($this->replyId)) {
                app(\App\Services\Workshop\WorkOrderLifecycleHandler::class)->handle($this->from, $this->replyId, $this->phoneId);

                return;
            }

            // Propuestas de cambios sobre órdenes abiertas (guardar, corregir,
            // descartar, elegir la orden): sin IA. El handler re-autoriza al
            // gestor y el servicio vuelve a validar estado, revisión y huellas.
            if (\App\Services\Workshop\WorkOrderAmendmentHandler::handles($this->replyId)) {
                app(\App\Services\Workshop\WorkOrderAmendmentHandler::class)->handle($this->from, $this->replyId, $this->phoneId);

                return;
            }

            // Selección del teléfono de un contacto compartido: sin IA. El
            // handler re-autoriza el contexto y toma el número de la tarjeta.
            if (WorkshopContactHandler::handles($this->replyId)) {
                app(WorkshopContactHandler::class)->handle($this->from, $this->replyId, $this->phoneId, $this->messageBody);

                return;
            }

            // Fotografías de órdenes (asociar, retirar, ver, elegir vehículo):
            // sin IA. El handler re-autoriza al gestor y el servicio vuelve a
            // validar taller, orden, placa y estado con bloqueo.
            if (WorkOrderPhotoHandler::handles($this->replyId)) {
                app(WorkOrderPhotoHandler::class)->handle($this->from, $this->replyId, $this->phoneId);

                return;
            }

            // Botones del propietario (confirmar / cancelar sus propuestas):
            // sin IA. El handler re-autoriza al propietario en cada pulsación.
            if (\App\Services\Owner\OwnerButtonHandler::handles($this->replyId)) {
                app(\App\Services\Owner\OwnerButtonHandler::class)->handle($this->from, $this->replyId, $this->phoneId);

                return;
            }

            // Registro como propietario (consentimiento con botón): sin IA,
            // siempre del número que pulsa.
            if (\App\Services\Owner\OwnerRegistrationService::handles($this->replyId)) {
                app(\App\Services\Owner\OwnerRegistrationService::class)->handle($this->from, $this->replyId, $this->phoneId);

                return;
            }

            // Botones del registro de talleres: acción explícita, sin IA,
            // sobre el borrador de la sesión del remitente.
            if (RegistrationButtonHandler::handles($this->replyId)) {
                app(RegistrationButtonHandler::class)->handle($this->from, $this->replyId, $this->phoneId);

                return;
            }

            // Imagen o documento, sin IA:
            // - remitente sin talleres operables: comprobante de pago de un
            //   taller en registro, exactamente como antes (PaymentReceiptIntake
            //   decide a qué taller pertenece; otros casos se ignoran);
            // - personal de un taller que además tiene un taller en registro:
            //   se pregunta con botones si es comprobante o foto de vehículo;
            // - personal de un taller: foto de una orden. Sigue la resolución
            //   de contexto normal y process() la recibe en el taller del contexto.
            if (PaymentReceiptIntake::handles($this->messageType)) {
                $photos = app(WorkOrderPhotoIntake::class);

                if (!$photos->claims($this->from)) {
                    app(PaymentReceiptIntake::class)->handle($this->from, $this->messageType, $this->mediaId, $this->mimeType, $this->phoneId);

                    return;
                }

                if ($photos->mayBeReceipt($this->from)) {
                    $photos->askKind($this->from, $this->messageType, $this->mediaId, $this->mimeType, $this->phoneId, $this->messageBody);

                    return;
                }
            }

            $inbound = new InboundMessage($this->messageBody, $this->messageType, $this->mediaId, $this->phoneId, $this->replyId);
            $resolution = $resolver->resolve($this->from, $inbound);
            $context = $resolution->context;

            if (!$resolution->hasContext()) {
                Log::info('CONTEXT_SELECTION_REQUIRED', [
                    'message_id' => $this->phoneId,
                    'status' => $resolution->status,
                    'options' => count($resolution->options),
                ]);

                ContextMenu::send($this->from, $resolution->options, $resolution->status === ContextResolution::INVALID_SELECTION);

                return;
            }

            // Contacto compartido: solo el personal de un taller puede usarlo
            // como teléfono del cliente; en otros contextos se ignora (como
            // antes). Los mensajes en espera solo se registran.
            if ($this->messageType === 'contacts' && $resolution->status !== ContextResolution::SELECTED) {
                foreach ($resolution->pending as $earlier) {
                    $this->process($context, $agent, $earlier, respond: false);
                }

                $context->isWorkshop()
                    ? app(WorkshopContactHandler::class)->receive($this->from, $context, $this->contacts, $this->phoneId)
                    : Log::info('CONTACT_SHARE_IGNORED', ['message_id' => $this->phoneId, 'context' => $context->key()]);

                return;
            }

            // Mensajes que esperaban la selección: entran al historial del
            // contexto en orden. El último pendiente (si el mensaje actual es
            // la selección) o el actual es el que recibe respuesta.
            $queue = $resolution->pending;
            if ($resolution->status !== ContextResolution::SELECTED) {
                $queue[] = $inbound;
            }

            if ($queue === []) {
                $this->reply($context, "Listo. Continuamos como «{$context->label()}». ¿En qué te ayudo?");

                return;
            }

            $last = array_pop($queue);
            foreach ($queue as $earlier) {
                $this->process($context, $agent, $earlier, respond: false);
            }

            $this->process($context, $agent, $last, respond: true);
        } catch (\Throwable $e) {
            Log::error('Job ProcessWhatsAppMessage error', [
                'context' => $context?->key(),
                'message_id' => $this->phoneId,
                ...LogContext::exception($e),
            ]);

            $context ? $this->reply($context, self::FALLBACK_REPLY) : WhatsAppService::sendMessage($this->from, self::FALLBACK_REPLY);
        }
    }

    public function failed(\Throwable $exception): void
    {
        // Plazo de retryUntil() vencido (o excepciones repetidas): el mensaje
        // queda sin responder y registrado en failed_jobs.
        Log::error('Job ProcessWhatsAppMessage failed', [
            'message_id' => $this->phoneId,
            ...LogContext::exception($exception),
        ]);
    }

    /**
     * Procesa un mensaje en un contexto ya autorizado. Con $respond = false
     * solo lo registra en el historial (mensajes previos en espera).
     */
    private function process(ConversationContext $context, ConversationAgent $agent, InboundMessage $message, bool $respond): void
    {
        $conversation = Conversation::forContext($context, $this->from);
        $conversation->update(['last_session_at' => now()]);

        // Imagen o documento (solo llega aquí del personal de un taller): foto
        // de una orden, sin IA, aunque haya intervención humana. El pie de
        // foto se guarda con la foto; nunca se envía a la IA.
        if (PaymentReceiptIntake::handles($message->type)) {
            app(WorkOrderPhotoHandler::class)->receiveInContext(
                $context, $this->from, (string) $message->type, $message->mediaId,
                $message->wamid === $this->phoneId ? $this->mimeType : null, $message->wamid, $message->body,
            );

            return;
        }

        // Intervención humana: se registra el mensaje, la IA no responde.
        if (!$conversation->bot_active) {
            Log::warning('BOT_DISABLED: Skipping AI response', ['context' => $context->key(), 'message_id' => $message->wamid]);
            $this->saveMessage($context, 'user', $message->body ?? ($message->isAudio() ? '🎤 [Audio]' : null));

            return;
        }

        $body = $message->body;

        if ($message->isAudio() && blank($body)) {
            $body = $this->transcribeAudio($context, $message, notifyOnFailure: $respond);

            if ($body === null) {
                return;
            }
        }

        if (blank($body)) {
            return;
        }

        if (!$respond) {
            $this->saveMessage($context, 'user', $body);

            return;
        }

        // Historial ANTES de guardar el mensaje actual (el agente lo recibe aparte).
        $history = $this->history($context);
        $this->saveMessage($context, 'user', $body);

        // «Confirmar» (u otra opción) ESCRITO con una vista previa de registro
        // vigente: no confirma nada; se reenvía la vista previa con sus botones.
        if ($context->type === ConversationContext::GUEST && app(RegistrationButtonHandler::class)->answerTypedChoice($this->from, $body)) {
            return;
        }

        // «registrarme como propietario»: desde cualquier perfil (también el
        // personal de un taller), sin IA. Solo envía el consentimiento con botones.
        if (\App\Services\Owner\OwnerRegistrationService::isCommand($body)) {
            app(\App\Services\Owner\OwnerRegistrationService::class)->offer($this->from, $context);

            return;
        }

        // «fotos pendientes» / «fotos orden 12»: atajos deterministas (sin IA)
        // que los mensajes de fotos indican al mecánico.
        if ($context->isWorkshop() && $this->answerPhotoCommand($context, $body)) {
            return;
        }

        try {
            $reply = $agent->reply($context, $this->from, $history, $body, $message->wamid);
        } catch (AIProviderException $e) {
            // Ningún proveedor respondió. El detalle lo registra FallbackAIProvider.
            Log::error('AI_AGENT_UNAVAILABLE', [
                'context' => $context->key(),
                'message_id' => $message->wamid,
                'reason' => $e->reason,
            ]);

            $this->reply($context, self::FALLBACK_REPLY);

            return;
        }

        Log::info('AI_AGENT_REPLY', [
            'context' => $context->key(),
            'message_id' => $message->wamid,
            'provider' => $reply->provider,
            'reply_length' => mb_strlen($reply->text),
            'tools' => $reply->toolCalls,
            'silent' => $reply->silent,
        ]);

        // Una tool ya entregó la respuesta (vista previa con botones).
        if ($reply->silent) {
            return;
        }

        $this->reply($context, $reply->text !== '' ? $reply->text : '¿Me repites, por favor? No logré procesar tu mensaje.');
    }

    /**
     * Atajos de fotos escritos por el personal del taller: «fotos pendientes»
     * y «fotos orden N» (con o sin «ver», «de la», «#»). Cualquier otro texto
     * sigue a la IA.
     */
    private function answerPhotoCommand(ConversationContext $context, string $body): bool
    {
        $text = Str::of($body)->ascii()->lower()->replaceMatches('/[^a-z0-9# ]+/', ' ')->squish()->value();

        $pending = preg_match('/^(ver )?(las )?fotos pendientes$/', $text) === 1;
        $order = preg_match('/^(ver )?(las )?fotos (de )?(la )?orden #? ?(\d+)$/', $text, $m) === 1 ? (int) $m[5] : null;

        if (!$pending && !$order) {
            return false;
        }

        $manager = \App\Models\StoreManager::with('store')
            ->where('store_id', $context->storeId)
            ->where('phone', \App\Support\Phone::normalize($this->from))
            ->where('is_active', true)
            ->first();

        if (!$manager) {
            return false;
        }

        $handler = app(WorkOrderPhotoHandler::class);

        if ($pending) {
            $handler->sendPendingList($manager, $this->from);

            return true;
        }

        try {
            $handler->offerOrderPhotos($manager, $order, null, $this->from);
        } catch (\App\Services\Workshop\WorkOrderException $e) {
            $this->reply($context, $e->errorCode === 'not_found' ? "No encontré la orden #{$order} en este taller." : $e->getMessage());
        }

        return true;
    }

    /** Envía la respuesta (con espacios normalizados) y la guarda en el historial del contexto. */
    private function reply(ConversationContext $context, string $text): void
    {
        $message = $this->saveMessage($context, 'assistant', $text);

        WhatsAppService::sendMessage($this->from, WhatsAppService::normalizeReplyText($text), $message?->id);
    }

    private function saveMessage(ConversationContext $context, string $role, ?string $content): ?WhatsAppMessage
    {
        if (blank($content)) {
            return null;
        }

        return WhatsAppMessage::create([
            ...$context->attributes(),
            'customer_phone' => $this->from,
            'role' => $role,
            'content' => $content,
        ]);
    }

    /**
     * Últimos 10 mensajes del teléfono EN ESTE CONTEXTO (incluye respuestas
     * del operador humano, guardadas como assistant). restaurant (rol
     * heredado) y system se mapean a roles válidos.
     */
    private function history(ConversationContext $context): array
    {
        return WhatsAppMessage::query()
            ->inContext($context, $this->from)
            // Un mensaje que no se confirmó como enviado (en curso, fallido o
            // con resultado desconocido) no es una comunicación hecha: la IA
            // no debe leerlo como tal. Sigue en la base para trazabilidad.
            ->where(fn ($q) => $q->whereNull('delivery_status')->orWhereNotIn('delivery_status', \App\Support\DeliveryStatus::UNCONFIRMED))
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->limit(10)
            ->get(['id', 'role', 'content'])
            ->reverse()
            ->map(fn (WhatsAppMessage $msg) => match ($msg->role) {
                'restaurant' => ['role' => 'user', 'content' => '[Negocio]: ' . $msg->content],
                'system' => ['role' => 'assistant', 'content' => $msg->content],
                default => ['role' => $msg->role, 'content' => $msg->content],
            })
            ->values()
            ->toArray();
    }

    /** Transcribe una nota de voz; null si no se pudo (y avisa si $notifyOnFailure). */
    private function transcribeAudio(ConversationContext $context, InboundMessage $message, bool $notifyOnFailure): ?string
    {
        if (!$message->mediaId) {
            Log::warning('Audio message missing media_id, cannot transcribe', ['message_id' => $message->wamid]);

            return null;
        }

        $localPath = WhatsAppService::downloadMedia($message->mediaId);

        if (!$localPath) {
            Log::error('Failed to download audio media for transcription', ['media_id' => $message->mediaId]);

            return null;
        }

        try {
            // Whisper solo existe en OpenAI: la key la decide la fuente central.
            $apiKey = \App\Services\Platform\PlatformSettings::transcriptionApiKey();

            if (blank($apiKey)) {
                throw new \RuntimeException('No OpenAI key available for transcription');
            }

            $text = (new OpenAIService($apiKey, 'whisper-1'))
                ->transcribeAudio(Storage::disk('local')->path($localPath));

            if (blank($text)) {
                throw new \RuntimeException('Transcription returned empty text');
            }

            return '🎤 [AUDIO]: ' . trim($text);
        } catch (\Throwable $e) {
            Log::error('Audio transcription failed', ['message_id' => $message->wamid, ...LogContext::exception($e)]);

            if ($notifyOnFailure) {
                $this->reply($context, 'No pude transcribir tu audio. Por favor intenta de nuevo o escríbeme tu pregunta.');
            }

            return null;
        } finally {
            if (Storage::disk('local')->exists($localPath)) {
                Storage::disk('local')->delete($localPath);
            }
        }
    }
}
