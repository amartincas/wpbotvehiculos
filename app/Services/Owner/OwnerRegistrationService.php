<?php

namespace App\Services\Owner;

use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\WhatsAppMessage;
use App\Services\Conversations\ConversationContext;
use App\Services\Identity\ConsentService;
use App\Services\Identity\IdentityService;
use App\Services\WhatsAppService;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;

/**
 * Autorregistro del propietario por WhatsApp. Exige consentimiento expreso
 * con botón: «Registrarme» guarda el consentimiento data_processing (con el
 * WAMID del botón y la versión del texto aceptado) y la fecha de registro.
 *
 * Registrarse NO da acceso automático a ningún vehículo: cada uno se vincula
 * y confirma después (OwnerVehicleService). Recibir un informe de un taller
 * no registra a nadie.
 *
 * Botones: owr:yes:{versión} / owr:no.
 */
class OwnerRegistrationService
{
    public const BUTTON_PREFIX = 'owr:';
    public const CONSENT_VERSION = 'v1';

    public const CONSENT_TEXT = "📋 Registro como propietario\n"
        . 'Al pulsar «Registrarme» autorizas a la plataforma a tratar tu número de WhatsApp, tu nombre y la información de los vehículos que vincules '
        . '(trabajos, compras y recordatorios que registres) para mostrarte tu historial y enviarte tus recordatorios.' . "\n"
        . 'Registrarte no te da acceso a ningún vehículo por sí solo: cada vehículo lo vinculas y confirmas tú. '
        . 'Verás solo las órdenes de talleres en las que tu número figura como cliente y lo que tú registres.';

    public const REGISTERED_TEXT = "✅ Quedaste registrado como propietario.\n"
        . 'Para empezar, vincula tu vehículo: escríbeme por ejemplo «vincular mi vehículo ABC123» y confírmalo con el botón.';

    /** Frase que cualquier número puede escribir para pedir el registro (también personal de talleres). */
    public const COMMAND = 'registrarme como propietario';

    public function __construct(
        private readonly IdentityService $identity,
        private readonly ConsentService $consents,
    ) {}

    public static function handles(?string $replyId): bool
    {
        return $replyId !== null && str_starts_with($replyId, self::BUTTON_PREFIX);
    }

    public static function isCommand(?string $text): bool
    {
        $normalized = \Illuminate\Support\Str::of((string) $text)->ascii()->lower()->replaceMatches('/[^a-z ]+/', ' ')->squish()->value();

        return $normalized === self::COMMAND;
    }

    public function isRegistered(string $phone): bool
    {
        return (bool) Contact::where('phone', Phone::normalize($phone))->first()?->isRegisteredOwner();
    }

    /** Envía la solicitud de consentimiento con botones (o avisa que ya está registrado). */
    public function offer(string $phone, ConversationContext $context): bool
    {
        if ($this->isRegistered($phone)) {
            $this->reply($context, $phone, 'Ya estás registrado como propietario. Escribe CAMBIAR si necesitas elegir el perfil de propietario.');

            return true;
        }

        $message = $this->save($context, $phone, self::CONSENT_TEXT);

        $sent = WhatsAppService::sendButtons($phone, self::CONSENT_TEXT, [
            self::BUTTON_PREFIX . 'yes:' . self::CONSENT_VERSION => 'Registrarme',
            self::BUTTON_PREFIX . 'no' => 'Cancelar',
        ], $message->id);

        if (!$sent) {
            $message->update(['delivery_status' => 'failed']);
        }

        return $sent;
    }

    /** Botón pulsado por el remitente (el registro es siempre del número que pulsa). */
    public function handle(string $from, string $replyId, ?string $wamid): void
    {
        $context = $this->isRegistered($from) ? ConversationContext::owner() : ConversationContext::guest();
        $this->save($context, $from, $replyId === self::BUTTON_PREFIX . 'no' ? '[Botón] Cancelar' : '[Botón] Registrarme', 'user');

        if ($replyId === self::BUTTON_PREFIX . 'no') {
            $this->reply($context, $from, 'Listo, no te registré. Puedes hacerlo cuando quieras escribiendo «registrarme como propietario».');

            return;
        }

        if ($replyId !== self::BUTTON_PREFIX . 'yes:' . self::CONSENT_VERSION) {
            $this->reply($context, $from, 'Esa opción ya no está disponible. Escribe «registrarme como propietario» para ver el registro vigente.');

            return;
        }

        $registered = DB::transaction(function () use ($from, $wamid) {
            $contact = $this->identity->contactFor($from);
            $contact = Contact::whereKey($contact->id)->lockForUpdate()->first();

            if ($contact->isRegisteredOwner()) {
                return false;
            }

            $this->consents->grant($contact->phone, ContactConsent::PURPOSE_DATA_PROCESSING, ContactConsent::SOURCE_WHATSAPP, 'owner_registration:' . self::CONSENT_VERSION . ':' . $wamid);
            $this->identity->registerOwner($contact->phone);

            return true;
        });

        $this->reply(ConversationContext::owner(), $from, $registered ? self::REGISTERED_TEXT : 'Ya estabas registrado como propietario. No se repitió el registro.');
    }

    private function reply(ConversationContext $context, string $phone, string $text): void
    {
        $message = $this->save($context, $phone, $text);
        WhatsAppService::sendMessage($phone, $text, $message->id);
    }

    private function save(ConversationContext $context, string $phone, string $content, string $role = 'assistant'): WhatsAppMessage
    {
        return WhatsAppMessage::create([
            ...$context->attributes(),
            'customer_phone' => Phone::normalize($phone),
            'role' => $role,
            'content' => $content,
        ]);
    }
}
