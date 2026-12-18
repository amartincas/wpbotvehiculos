<?php

namespace App\Services\Registration;

use App\Models\Contact;
use App\Models\Store;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSession;
use App\Models\WhatsAppTemplate;
use App\Services\Conversations\ConversationContext;
use App\Services\WhatsAppService;

/**
 * Entrega de avisos al RESPONSABLE que registró el taller por WhatsApp
 * (stores.registered_by_contact_id → contacts.phone). Nunca a otro número.
 *
 * Política de WhatsApp: texto libre solo si su ventana de 24 h está abierta;
 * fuera de ella, la plantilla aprobada del uso indicado (categoría utility).
 * Sin ventana ni plantilla no se envía nada. El mensaje queda en el
 * historial del contexto indicado. No lanza excepciones de envío: devuelve
 * el resultado para que quien llama lo registre.
 */
class RegistrantNotifier
{
    public const SENT_TEXT = 'sent_text';
    public const SENT_TEMPLATE = 'sent_template';
    public const NOT_WHATSAPP_REGISTRATION = 'not_whatsapp_registration';
    public const TEMPLATE_UNAVAILABLE = 'template_unavailable';
    public const SEND_FAILED = 'send_failed';

    /** Límite de cada variable de plantilla (texto en una línea). */
    private const MAX_VARIABLE = 200;

    /** Mensaje local del último deliver() (null si no se llegó a enviar). */
    public ?int $lastMessageId = null;

    /**
     * Fallo del último deliver() con SEND_FAILED (ver WhatsAppService::lastSendFailure).
     *
     * @var array{kind: string, detail: string}|null
     */
    public ?array $lastFailure = null;

    public function recipient(Store $store): ?Contact
    {
        return $store->registered_by_contact_id ? $store->registeredBy()->first() : null;
    }

    /**
     * @param  string  $text  texto libre (dentro de la ventana de 24 h)
     * @param  string  $purpose  uso de plantilla (fuera de la ventana)
     * @param  array<string, string>  $fields  valores para el parameters_map de la plantilla
     */
    public function deliver(Store $store, ConversationContext $context, string $text, string $purpose, array $fields): string
    {
        $this->lastMessageId = null;
        $this->lastFailure = null;
        $contact = $this->recipient($store);

        if ($contact === null) {
            return self::NOT_WHATSAPP_REGISTRATION;
        }

        return $this->deliverToContact($contact, $context, $text, $purpose, $fields);
    }

    /**
     * Misma política (texto libre en la ventana de 24 h; si no, plantilla
     * aprobada del uso; si no, nada) para un contacto ya determinado por
     * quien llama (p. ej. el propietario de un recordatorio).
     *
     * @param  array<string, string>  $fields
     */
    public function deliverToContact(Contact $contact, ConversationContext $context, string $text, string $purpose, array $fields): string
    {
        $this->lastMessageId = null;
        $this->lastFailure = null;

        if (WhatsAppSession::canReceiveFreeText($contact->phone)) {
            $message = $this->save($context, $contact, $text);

            return $this->result(WhatsAppService::sendMessage($contact->phone, $text, $message->id), $message, self::SENT_TEXT);
        }

        $template = WhatsAppTemplate::approvedFor($purpose);

        // Operativa: solo la categoría exigida para el uso (el modelo ya lo valida al guardar).
        if ($template === null || $template->type !== (WhatsAppTemplate::PURPOSES[$purpose] ?? null)) {
            return self::TEMPLATE_UNAVAILABLE;
        }

        $map = $template->parameters_map ?? [];
        ksort($map);
        $variables = array_values(array_map(fn ($key) => self::variable($fields[$key] ?? ''), $map));
        $message = $this->save($context, $contact, $template->body_preview ?: "[Plantilla {$template->name}]");

        return $this->result(
            WhatsAppService::sendTemplateMessage($contact->phone, $template->name, $template->language, $variables, $message->id),
            $message,
            self::SENT_TEMPLATE,
        );
    }

    public static function wasSent(string $outcome): bool
    {
        return in_array($outcome, [self::SENT_TEXT, self::SENT_TEMPLATE], true);
    }

    /**
     * Meta no admite saltos de línea, tabulaciones ni espacios repetidos en
     * las variables: se dejan en una línea y con longitud acotada.
     */
    private static function variable(mixed $value): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', (string) $value));

        return $value === '' ? '-' : \Illuminate\Support\Str::limit($value, self::MAX_VARIABLE);
    }

    private function result(bool $sent, WhatsAppMessage $message, string $success): string
    {
        $this->lastMessageId = $message->id;

        if ($sent) {
            return $success;
        }

        $message->update(['delivery_status' => 'failed']);
        $this->lastFailure = WhatsAppService::lastSendFailure()
            ?? ['kind' => WhatsAppService::FAILURE_UNCERTAIN, 'detail' => 'Fallo de envío sin detalle.'];

        return self::SEND_FAILED;
    }

    private function save(ConversationContext $context, Contact $contact, string $content): WhatsAppMessage
    {
        return WhatsAppMessage::create([
            ...$context->attributes(),
            'customer_phone' => $contact->phone,
            'role' => 'assistant',
            'content' => $content,
        ]);
    }
}
