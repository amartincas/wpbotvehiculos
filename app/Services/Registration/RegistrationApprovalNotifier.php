<?php

namespace App\Services\Registration;

use App\Models\Store;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Conversations\ConversationContext;
use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Log;

/**
 * Aviso al solicitante de que su registro de taller (hecho por WhatsApp)
 * fue APROBADO. Se envía después del commit de la aprobación y nunca la
 * condiciona: sin plantilla aprobada no se envía nada; un fallo de Meta solo
 * se registra.
 *
 * Solo para talleres con registered_by_contact_id (registro por WhatsApp);
 * los creados desde el panel u otra vía no reciben este aviso.
 *
 * La plantilla (purpose registration_approved, categoría utility) se crea y
 * aprueba manualmente en Meta y se registra en el panel. Su texto debe
 * aclarar que el registro fue aprobado pero que el taller aún no opera hasta
 * completar el pago correspondiente (ver SUGGESTED_BODY).
 *
 * Variables: parameters_map de la plantilla ({posición: campo}) con los
 * campos store_name, city y person_name.
 */
class RegistrationApprovalNotifier
{
    public const SENT = 'sent';
    public const NOT_WHATSAPP_REGISTRATION = 'not_whatsapp_registration';
    public const TEMPLATE_UNAVAILABLE = 'template_unavailable';
    public const SEND_FAILED = 'send_failed';

    /** Texto sugerido para crear la plantilla en Meta (trámite manual). */
    public const SUGGESTED_BODY = 'Hola {{1}}, el registro del taller {{2}} fue aprobado. '
        . 'El taller todavía no está habilitado para operar: se habilitará cuando se complete el pago de la suscripción correspondiente.';

    public function notify(Store $store): string
    {
        try {
            return $this->send($store);
        } catch (\Throwable $e) {
            Log::warning('REGISTRATION_APPROVED_NOT_DELIVERED', ['store_id' => $store->id, 'error' => $e::class]);

            return self::SEND_FAILED;
        }
    }

    private function send(Store $store): string
    {
        $contact = $store->registered_by_contact_id ? $store->registeredBy()->first() : null;

        if ($contact === null) {
            return self::NOT_WHATSAPP_REGISTRATION;
        }

        $template = WhatsAppTemplate::approvedFor(WhatsAppTemplate::PURPOSE_REGISTRATION_APPROVED);

        // Operativa: solo utility (el modelo ya lo exige al guardar; se verifica de nuevo al enviar).
        if ($template === null || $template->type !== WhatsAppTemplate::PURPOSES[WhatsAppTemplate::PURPOSE_REGISTRATION_APPROVED]) {
            Log::info('REGISTRATION_APPROVED_TEMPLATE_UNAVAILABLE', ['store_id' => $store->id]);

            return self::TEMPLATE_UNAVAILABLE;
        }

        $fields = [
            'store_name' => (string) $store->name,
            'city' => (string) $store->city,
            'person_name' => (string) $contact->name,
        ];
        $map = $template->parameters_map ?? [];
        ksort($map);
        $variables = array_values(array_map(fn ($key) => trim($fields[$key] ?? '') ?: '-', $map));

        $message = WhatsAppMessage::create([
            ...($contact->isRegisteredOwner() ? ConversationContext::owner() : ConversationContext::guest())->attributes(),
            'customer_phone' => $contact->phone,
            'role' => 'assistant',
            'content' => $template->body_preview ?: "[Plantilla {$template->name}]",
        ]);

        if (WhatsAppService::sendTemplateMessage($contact->phone, $template->name, $template->language, $variables, $message->id)) {
            Log::info('REGISTRATION_APPROVED_NOTIFIED', ['store_id' => $store->id]);

            return self::SENT;
        }

        $message->update(['delivery_status' => 'failed']);
        Log::warning('REGISTRATION_APPROVED_NOT_DELIVERED', ['store_id' => $store->id, 'error' => 'send_failed']);

        return self::SEND_FAILED;
    }
}
