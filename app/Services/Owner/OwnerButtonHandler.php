<?php

namespace App\Services\Owner;

use App\Models\WhatsAppMessage;
use App\Services\Conversations\ConversationContext;
use App\Services\WhatsAppService;
use App\Support\Phone;
use Illuminate\Support\Facades\Log;

/**
 * Botones «Confirmar» / «Cancelar» de las propuestas del propietario,
 * atendidos SIN IA. Se re-autoriza al remitente en cada pulsación
 * (OwnerAccess) y la propuesta debe ser SUYA: un id ajeno o manipulado no
 * alcanza datos de otro número.
 */
class OwnerButtonHandler
{
    public function __construct(
        private readonly OwnerAccess $access,
        private readonly OwnerDraftService $drafts,
    ) {}

    public static function handles(?string $replyId): bool
    {
        return OwnerDraftService::handles($replyId);
    }

    public function handle(string $from, string $replyId, ?string $wamid): void
    {
        $context = ConversationContext::owner();
        $button = OwnerDraftService::parseButton($replyId);
        $this->save($context, $from, 'user', '[Botón] ' . (($button['action'] ?? null) === OwnerDraftService::ACTION_CANCEL ? 'Cancelar' : 'Confirmar'));

        try {
            $owner = $this->access->authorizePhone($from);
        } catch (OwnerException $e) {
            Log::info('OWNER_BUTTON_DENIED', ['message_id' => $wamid, 'reason' => $e->errorCode]);
            $this->reply($context, $from, $e->getMessage() . ' No se guardó nada.');

            return;
        }

        if ($button === null) {
            $this->reply($context, $from, OwnerDraftService::NOT_AVAILABLE);

            return;
        }

        $this->reply($context, $from, $this->drafts->decide($owner, $button, $wamid));
    }

    private function reply(ConversationContext $context, string $phone, string $text): void
    {
        $message = $this->save($context, $phone, 'assistant', $text);
        WhatsAppService::sendMessage($phone, $text, $message->id);
    }

    private function save(ConversationContext $context, string $phone, string $role, string $content): WhatsAppMessage
    {
        return WhatsAppMessage::create([
            ...$context->attributes(),
            'customer_phone' => Phone::normalize($phone),
            'role' => $role,
            'content' => $content,
        ]);
    }
}
