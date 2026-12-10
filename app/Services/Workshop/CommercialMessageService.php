<?php

namespace App\Services\Workshop;

use App\Models\ContactConsent;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Conversations\ConversationContext;
use App\Services\Identity\ConsentService;
use App\Services\Identity\IdentityService;
use App\Services\WhatsAppService;
use App\Support\Phone;

/**
 * Comunicaciones COMERCIALES de la plataforma (invitación a registrarse y
 * suscribirse). Separadas de las operativas: exigen autorización comercial
 * vigente e independiente, y una plantilla de categoría marketing aprobada.
 * Nunca se envían automáticamente por haber recibido un informe.
 */
class CommercialMessageService
{
    public const SENT = 'sent';
    public const NO_CONSENT = 'no_consent';
    public const TEMPLATE_UNAVAILABLE = 'template_unavailable';
    public const SEND_FAILED = 'send_failed';

    public function __construct(
        private readonly ConsentService $consents,
        private readonly IdentityService $identity,
    ) {}

    public function sendInvitation(string $phone): string
    {
        $phone = Phone::normalizeOrFail($phone);

        if (!$this->consents->hasConsent($phone, ContactConsent::PURPOSE_COMMERCIAL)) {
            return self::NO_CONSENT;
        }

        $template = WhatsAppTemplate::approvedFor(WhatsAppTemplate::PURPOSE_COMMERCIAL_INVITATION);

        if (!$template) {
            return self::TEMPLATE_UNAVAILABLE;
        }

        $context = $this->identity->resolve($phone)->isRegisteredOwner() ? ConversationContext::owner() : ConversationContext::guest();
        $message = WhatsAppMessage::create([
            ...$context->attributes(),
            'customer_phone' => $phone,
            'role' => 'assistant',
            'content' => $template->body_preview,
        ]);

        return WhatsAppService::sendTemplateMessage($phone, $template->name, $template->language, [], $message->id)
            ? self::SENT
            : self::SEND_FAILED;
    }
}
