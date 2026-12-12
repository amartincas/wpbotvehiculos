<?php

namespace App\Services\Registration;

use App\Models\Store;
use App\Models\WhatsAppMessage;
use App\Services\Conversations\ConversationContext;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Log;

/**
 * Botones del registro de talleres por WhatsApp, atendidos SIN IA:
 *   wsr:{ok|edit|no}:{nonce}:{versión}  confirmar / corregir / cancelar.
 *
 * Todo se decide sobre el borrador de la sesión del REMITENTE (el teléfono
 * que pulsa); un id manipulado o ajeno no alcanza borradores ni talleres de
 * otro número. Las operaciones las hace WorkshopRegistrationService; aquí
 * solo se traducen los resultados a respuestas y se guarda el historial en
 * el contexto de invitado.
 */
class RegistrationButtonHandler
{
    public const NOT_AVAILABLE = 'Esa opción de registro ya no está disponible.';
    public const PREVIEW_FAILED_NOTICE = 'No pude enviarte la vista previa del registro. Escríbeme de nuevo en unos minutos.';

    public function __construct(
        private readonly WorkshopRegistrationService $registrations,
    ) {}

    public static function handles(?string $replyId): bool
    {
        return $replyId !== null && str_starts_with($replyId, WorkshopRegistrationService::BUTTON_PREFIX);
    }

    public function handle(string $from, string $replyId, ?string $wamid): void
    {
        $context = ConversationContext::guest();
        $button = WorkshopRegistrationService::parseButton($replyId);

        $this->save($context, $from, 'user', '[Botón] ' . $this->label($button['action'] ?? null));

        if ($button === null) {
            $this->log($wamid, null, 'malformed');
            $this->reply($context, $from, self::NOT_AVAILABLE);

            return;
        }

        try {
            [$outcome, $text] = match ($button['action']) {
                WorkshopRegistrationService::ACTION_CONFIRM => $this->confirm($from, $button, $wamid),
                WorkshopRegistrationService::ACTION_CORRECT => $this->correct($from, $button),
                WorkshopRegistrationService::ACTION_CANCEL => $this->cancel($from, $button),
            };
        } catch (RegistrationException $e) {
            $this->log($wamid, $button['action'], $e->errorCode);
            $this->reply($context, $from, $this->explain($e));

            // Vista previa vieja o ajena: se muestra la vigente para decidir sobre ella.
            if (in_array($e->errorCode, [RegistrationException::STALE, RegistrationException::NO_DRAFT], true)) {
                $current = $this->registrations->draftFor($from);

                if ($current !== null && $current['status'] === WorkshopRegistrationService::STATUS_PROPOSED
                    && ! $this->sendPreview($current, $from)) {
                    $this->reply($context, $from, self::PREVIEW_FAILED_NOTICE);
                }
            }

            return;
        }

        $this->log($wamid, $button['action'], $outcome);
        $this->reply($context, $from, $text);
    }

    /**
     * Envía la vista previa del borrador con sus botones y la guarda en el
     * historial de invitado. Devuelve true solo si llegaron los botones.
     *
     * Si falla, marca el mensaje como fallido y lo registra, pero NO avisa al
     * usuario: comunicar el fallo es responsabilidad de quien llama (un único
     * aviso por fallo).
     */
    public function sendPreview(array $draft, string $phone): bool
    {
        $body = $this->registrations->previewText($draft);
        $message = $this->save(ConversationContext::guest(), $phone, 'assistant', $body);

        if (WhatsAppService::sendButtons($phone, $body, $this->registrations->buttons($draft), $message->id)) {
            return true;
        }

        $message->update(['delivery_status' => 'failed']);
        Log::warning('REGISTRATION_PREVIEW_NOT_DELIVERED', ['version' => $draft['version']]);

        return false;
    }

    /** @return array{0: string, 1: string} */
    private function confirm(string $from, array $button, ?string $wamid): array
    {
        $result = $this->registrations->confirm($from, $button['nonce'], $button['version'], $wamid);

        if ($result->code === RegistrationResult::ALREADY_REGISTERED) {
            return ['already_registered', $this->alreadyDone($result->store)];
        }

        return ['registered', "✅ Recibimos la solicitud de registro del taller «{$result->store->name}» ({$result->store->city}).\n"
            . 'Queda pendiente de revisión por el equipo de la plataforma; todavía no está activo. Te avisaremos por aquí cuando sea revisada.'];
    }

    /** @return array{0: string, 1: string} */
    private function correct(string $from, array $button): array
    {
        if ($store = $this->consumed($from, $button['nonce'])) {
            return ['already_registered', $this->alreadyDone($store)];
        }

        $this->registrations->startCorrection($from, $button['nonce'], $button['version']);

        return ['correcting', 'Escríbeme los datos corregidos: nombre del taller, ciudad y nombre del responsable. '
            . 'Te enviaré una nueva vista previa para confirmar; la anterior ya no es válida.'];
    }

    /** @return array{0: string, 1: string} */
    private function cancel(string $from, array $button): array
    {
        if ($store = $this->consumed($from, $button['nonce'])) {
            return ['already_registered', $this->alreadyDone($store)];
        }

        return $this->registrations->cancel($from, $button['nonce'])
            ? ['cancelled', 'Registro cancelado. No se creó ningún taller.']
            : ['not_available', 'Esa propuesta de registro ya no estaba activa. No se creó ningún taller.'];
    }

    /** Taller ya creado por ESTE remitente con ese nonce (botón repetido tras confirmar). */
    private function consumed(string $from, string $nonce): ?Store
    {
        return Store::where('registration_reference', WorkshopRegistrationService::referenceFor($nonce))->registeredByPhone($from)->first();
    }

    private function alreadyDone(Store $store): string
    {
        return match (true) {
            $store->isRejected() => "La solicitud del taller «{$store->name}» ya fue revisada y no fue aprobada. Si quieres, puedes enviar una nueva solicitud.",
            $store->isApproved() => "La solicitud del taller «{$store->name}» ya fue revisada y aprobada. No se creó otra.",
            default => "La solicitud del taller «{$store->name}» ya fue registrada y está pendiente de revisión. No se creó otra.",
        };
    }

    private function explain(RegistrationException $e): string
    {
        return match ($e->errorCode) {
            RegistrationException::NO_DRAFT => self::NOT_AVAILABLE,
            RegistrationException::EXPIRED => 'La propuesta de registro venció (30 minutos). Escríbeme de nuevo los datos del taller para generar una nueva.',
            RegistrationException::STALE => 'Esa vista previa ya no es la vigente.',
            default => $e->getMessage(),
        };
    }

    private function label(?string $action): string
    {
        return match ($action) {
            WorkshopRegistrationService::ACTION_CONFIRM => 'Confirmar registro',
            WorkshopRegistrationService::ACTION_CORRECT => 'Corregir registro',
            WorkshopRegistrationService::ACTION_CANCEL => 'Cancelar registro',
            default => 'Registro (opción no válida)',
        };
    }

    private function log(?string $wamid, ?string $action, string $outcome): void
    {
        Log::info('REGISTRATION_BUTTON', ['message_id' => $wamid, 'action' => $action, 'outcome' => $outcome]);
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
