<?php

namespace App\Services\Registration;

use App\Models\Store;
use App\Models\WhatsAppTemplate;
use App\Services\Conversations\ConversationContext;
use Illuminate\Support\Facades\Log;

/**
 * Aviso al solicitante de que su registro de taller (hecho por WhatsApp)
 * fue APROBADO (no activo). Se envía después del commit de la aprobación y
 * nunca la condiciona: texto libre si su ventana de 24 h está abierta; si
 * no, plantilla aprobada; sin ninguna de las dos no se envía nada. Un fallo
 * de Meta solo se registra (RegistrantNotifier).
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

    public function __construct(private readonly RegistrantNotifier $registrant) {}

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
        $contact = $this->registrant->recipient($store);

        if ($contact === null) {
            return self::NOT_WHATSAPP_REGISTRATION;
        }

        $outcome = $this->registrant->deliver(
            $store,
            $contact->isRegisteredOwner() ? ConversationContext::owner() : ConversationContext::guest(),
            self::freeText($store, (string) $contact->name),
            WhatsAppTemplate::PURPOSE_REGISTRATION_APPROVED,
            ['store_name' => (string) $store->name, 'city' => (string) $store->city, 'person_name' => (string) $contact->name],
        );

        if (RegistrantNotifier::wasSent($outcome)) {
            Log::info('REGISTRATION_APPROVED_NOTIFIED', ['store_id' => $store->id, 'channel' => $outcome]);

            return self::SENT;
        }

        if ($outcome === RegistrantNotifier::TEMPLATE_UNAVAILABLE) {
            Log::info('REGISTRATION_APPROVED_TEMPLATE_UNAVAILABLE', ['store_id' => $store->id]);

            return self::TEMPLATE_UNAVAILABLE;
        }

        Log::warning('REGISTRATION_APPROVED_NOT_DELIVERED', ['store_id' => $store->id, 'error' => 'send_failed']);

        return self::SEND_FAILED;
    }

    /** Texto dentro de la ventana de 24 h: mismo contenido que la plantilla sugerida. */
    public static function freeText(Store $store, string $personName): string
    {
        return 'Hola ' . (trim($personName) ?: 'responsable') . ", el registro del taller {$store->name} fue aprobado. "
            . 'El taller todavía no está habilitado para operar: se habilitará cuando se complete el pago de la suscripción correspondiente.';
    }
}
