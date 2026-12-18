<?php

namespace App\Services\AI\Tools;

use App\Models\Store;
use App\Services\Platform\PlatformSettings;
use App\Services\Registration\RegistrationButtonHandler;
use App\Services\Registration\RegistrationException;
use App\Services\Registration\WorkshopRegistrationService;

/**
 * Tools del contacto sin registro (contexto invitado): proponer el registro
 * de un taller y volver a mostrar la propuesta vigente. La IA recopila
 * nombre del taller, ciudad y nombre del responsable; el teléfono es el del
 * remitente (lo fija el sistema en el constructor). La propuesta queda como
 * borrador; el usuario confirma con el botón y el backend registra
 * (RegistrationButtonHandler). Ni la IA ni estas tools registran, aprueban
 * o activan talleres.
 *
 * Cuando la vista previa con botones llega, ELLA es la respuesta del turno:
 * el texto de la IA no se envía (DeliversOwnReply), para no duplicar
 * mensajes ni dar instrucciones distintas a las de los botones.
 */
class GuestTools implements AgentTools, DeliversOwnReply
{
    public const PROPOSE_REGISTRATION = 'propose_workshop_registration';
    public const SHOW_REGISTRATION = 'show_workshop_registration';
    public const PROPOSE_OWNER_REGISTRATION = 'propose_owner_registration';

    /** Únicos argumentos aceptados; cualquier otro (teléfono, estado, permisos…) se descarta. */
    public const FIELDS = ['workshop_name', 'city', 'person_name'];

    public const PREVIEW_FAILED_NOTICE = '⚠️ La vista previa con los botones no llegó, así que el registro NO se ha hecho. Escríbeme de nuevo en unos minutos para reenviarla.';

    /** Nonce de la propuesta cuya vista previa se envía al terminar esta respuesta. */
    private ?string $previewNonce = null;

    /** La vista previa llegó en esta respuesta. */
    private bool $previewDelivered = false;

    /** Esta respuesta pidió enviar el registro como propietario (con su consentimiento). */
    private bool $ownerRegistrationRequested = false;

    public function __construct(
        private readonly string $phone,
        private readonly WorkshopRegistrationService $registrations,
        private readonly RegistrationButtonHandler $buttons,
    ) {}

    public function definitions(): array
    {
        return [
            ToolResult::fn(self::PROPOSE_REGISTRATION,
                'Propone el registro de un taller con los datos que dio el usuario. NO registra: el sistema envía una vista previa con botones y el taller solo se registra si el usuario pulsa el botón «Confirmar».', [
                    'type' => 'object',
                    'properties' => [
                        'workshop_name' => ['type' => 'string', 'description' => 'Nombre del taller (3 a 100 caracteres).'],
                        'city' => ['type' => 'string', 'description' => 'Ciudad del taller (2 a 100 caracteres).'],
                        'person_name' => ['type' => 'string', 'description' => 'Nombre de la persona responsable (2 a 100 caracteres).'],
                    ],
                    'required' => self::FIELDS,
                    'additionalProperties' => false,
                ]),
            ToolResult::fn(self::SHOW_REGISTRATION,
                'Reenvía al usuario su propuesta de registro vigente con los botones (solo lectura: no cambia nada). Úsala si pide ver su solicitud o dice que no le llegaron o no encuentra los botones.', [
                    'type' => 'object',
                    'properties' => new \stdClass,
                    'additionalProperties' => false,
                ]),
            ToolResult::fn(self::PROPOSE_OWNER_REGISTRATION,
                'Envía al usuario el registro como PROPIETARIO de vehículo (texto de consentimiento con los botones «Registrarme» y «Cancelar»). NO lo registra: solo el botón registra.', [
                    'type' => 'object',
                    'properties' => new \stdClass,
                    'additionalProperties' => false,
                ]),
        ];
    }

    public function instructions(): string
    {
        $rules = <<<'TXT'
### REGISTRO DE TALLERES
- Si el usuario quiere registrar su taller, pide SOLO: nombre del taller, ciudad y nombre del responsable. No pidas el teléfono: se usa el número de WhatsApp desde el que escribe. No pidas ni envíes estado, permisos, aprobación ni otros datos.
- Con los tres datos, usa propose_workshop_registration. El sistema envía la vista previa con los botones Confirmar, Corregir y Cancelar, y esa vista previa ES tu respuesta: no la resumas ni la repitas.
- El registro se hace SOLO cuando el usuario pulsa el botón «Confirmar». Escribir «confirmar» no registra nada: nunca digas que escribir una palabra equivale a pulsar un botón.
- Si pide ver su solicitud o no encuentra los botones, usa show_workshop_registration.
- Nunca digas que el taller quedó registrado, aprobado o activo. Tras confirmar, la solicitud queda pendiente de revisión por el equipo de la plataforma.
- Para corregir, el usuario pulsa «Corregir» y te envía los cambios; entonces vuelve a usar propose_workshop_registration con los TRES datos (los que no cambian, iguales). Si cambia un dato antes de pulsar un botón, también vuelve a proponer: la vista previa anterior deja de valer.
- Si una tool devuelve un error, explícalo con su mensaje y pide solo lo necesario. Si es pending_exists, informa que ya tiene una solicitud pendiente de revisión y no inicies otra.
- Fuera del registro de talleres no tienes acceso a registros: no puedes consultar ni modificar datos.

### REGISTRO COMO PROPIETARIO
- Este número NO está registrado como propietario: no puede consultar historiales ni registrar trabajos. Recibir un informe de un taller no da acceso al historial.
- Si quiere consultar el historial de su vehículo, registrar mantenimientos o recibir recordatorios, explícale que debe registrarse como propietario y, si acepta, usa propose_owner_registration. El sistema le envía el texto de consentimiento con los botones: esa es la respuesta. Nunca digas que quedó registrado: solo el botón «Registrarme» lo registra.
- Después de registrarse deberá vincular y confirmar cada vehículo; solo verá las órdenes de talleres en que su número figura como cliente y lo que él registre.
TXT;

        return implode("\n\n", array_filter([$rules, $this->stateSection()]));
    }

    public function execute(string $name, string $argumentsJson): array
    {
        $args = ToolResult::decode($argumentsJson);

        if ($args === null) {
            return ToolResult::error('invalid_arguments', 'Argumentos inválidos.');
        }

        return match ($name) {
            self::PROPOSE_REGISTRATION => $this->propose($args),
            self::SHOW_REGISTRATION => $this->show(),
            self::PROPOSE_OWNER_REGISTRATION => $this->proposeOwnerRegistration(),
            default => ToolResult::error('unknown_tool', "Tool desconocida: {$name}"),
        };
    }

    private function propose(array $args): array
    {
        $before = $this->registrations->draftFor($this->phone)['nonce'] ?? null;

        try {
            $draft = $this->registrations->propose($this->phone, array_intersect_key($args, array_flip(self::FIELDS)));
        } catch (RegistrationException $e) {
            return ToolResult::error($e->errorCode, $e->getMessage(), $e->errors);
        }

        $this->previewNonce = $draft['nonce'];

        return ToolResult::ok([
            'status' => $before === $draft['nonce'] ? 'same_proposal_resent' : 'preview_pending_confirmation',
            'registered' => false,
            'data' => $draft['data'],
            'message' => 'El sistema envía la vista previa con los botones: esa es la respuesta al usuario. No hay ningún taller registrado hasta que pulse el botón «Confirmar».',
        ]);
    }

    /** Solo lectura: reenvía la vista previa vigente (mismo nonce y versión). */
    private function show(): array
    {
        if ($pending = $this->pendingStore()) {
            return ToolResult::error('pending_exists', "Este número ya registró el taller «{$pending->name}»; la solicitud está pendiente. No hay una propuesta por confirmar.");
        }

        $draft = $this->registrations->draftFor($this->phone);

        if ($draft === null) {
            return ToolResult::error('no_draft', 'No hay una propuesta de registro vigente (no existe o venció a los 30 minutos). Pide los tres datos para generar una nueva.');
        }

        if ($draft['status'] !== WorkshopRegistrationService::STATUS_PROPOSED) {
            return ToolResult::error('editing', 'El usuario pulsó «Corregir»: pídele los datos corregidos para generar una vista previa nueva.');
        }

        $this->previewNonce = $draft['nonce'];

        return ToolResult::ok(['status' => 'preview_resent', 'message' => 'El sistema reenvía la vista previa con los botones: esa es la respuesta al usuario.']);
    }

    private function proposeOwnerRegistration(): array
    {
        $this->ownerRegistrationRequested = true;

        return ToolResult::ok([
            'status' => 'owner_registration_offer_pending',
            'registered' => false,
            'message' => 'El sistema envía el texto de consentimiento con los botones «Registrarme» y «Cancelar»: esa es la respuesta al usuario. No está registrado hasta que pulse «Registrarme».',
        ]);
    }

    /** Envía la vista previa de la propuesta vigente si esta respuesta la pidió. */
    public function finish(): ?string
    {
        if ($this->ownerRegistrationRequested) {
            $this->ownerRegistrationRequested = false;

            if (app(\App\Services\Owner\OwnerRegistrationService::class)->offer($this->phone, \App\Services\Conversations\ConversationContext::guest())) {
                $this->previewDelivered = true;
            }
        }

        if ($this->previewNonce === null) {
            return null;
        }

        $nonce = $this->previewNonce;
        $this->previewNonce = null;
        $draft = $this->registrations->draftFor($this->phone);

        if ($draft === null || $draft['nonce'] !== $nonce || $draft['status'] !== WorkshopRegistrationService::STATUS_PROPOSED) {
            return null;
        }

        if (! $this->buttons->sendPreview($draft, $this->phone)) {
            return self::PREVIEW_FAILED_NOTICE;
        }

        $this->previewDelivered = true;

        return null;
    }

    public function deliveredOwnReply(): bool
    {
        return $this->previewDelivered;
    }

    /** Taller registrado por este número y aún en trámite (pendiente, sin rechazo). */
    private function pendingStore(): ?Store
    {
        return Store::where('status', Store::STATUS_PENDING)
            ->where(fn ($q) => $q->whereNull('review_decision')->orWhere('review_decision', Store::REVIEW_APPROVED))
            ->registeredByPhone($this->phone)
            ->latest('id')
            ->first();
    }

    /** Estado actual del registro de ESTE remitente, para que la IA no repita ni invente. */
    private function stateSection(): ?string
    {
        if ($pending = $this->pendingStore()) {
            $review = $pending->isApproved()
                ? 'El registro ya fue APROBADO, pero el taller todavía NO está activo: se activa cuando el equipo valide el pago de la suscripción.'
                : 'Está pendiente de revisión por el equipo de la plataforma.';
            $instructions = PlatformSettings::workshopPaymentInstructions();
            $payment = $instructions !== null
                ? "Instrucciones de pago (cítalas tal cual si las pide; no agregues precios ni cuentas que no estén aquí):\n{$instructions}"
                : 'No hay instrucciones de pago configuradas: si pregunta cómo pagar o cuánto cuesta, dile que el equipo de la plataforma se las enviará por aquí. No inventes precios ni cuentas.';

            return "### SOLICITUD DE REGISTRO EN TRÁMITE\nEste número ya registró el taller «{$pending->name}». {$review} No propongas otro registro.\n"
                . "{$payment}\nEl comprobante de pago se envía como foto o PDF en este chat; el sistema lo recibe y el equipo lo revisa. Tú no validas pagos ni activas talleres.";
        }

        $draft = $this->registrations->draftFor($this->phone);

        if ($draft === null) {
            return null;
        }

        $d = $draft['data'];
        $data = "taller «{$d['workshop_name']}», ciudad «{$d['city']}», responsable «{$d['person_name']}»";

        return $draft['status'] === WorkshopRegistrationService::STATUS_EDITING
            ? "### REGISTRO EN CORRECCIÓN\nEl usuario pulsó «Corregir» sobre: {$data}. Pídele qué quiere cambiar y vuelve a proponer con los tres datos. Si escribe «confirmar» o «cancelar», explícale que primero debe enviar los datos corregidos: se generará una vista previa nueva con botones."
            : "### PROPUESTA DE REGISTRO PENDIENTE\nVista previa enviada (sin confirmar): {$data}. El usuario debe pulsar uno de sus botones (Confirmar, Corregir o Cancelar). Si no los encuentra, usa show_workshop_registration.";
    }
}
