<?php

namespace App\Services\AI\Tools;

use App\Models\Store;
use App\Services\Registration\RegistrationButtonHandler;
use App\Services\Registration\RegistrationException;
use App\Services\Registration\WorkshopRegistrationService;

/**
 * Tools del contacto sin registro (contexto invitado): SOLO proponer el
 * registro de un taller. La IA recopila nombre del taller, ciudad y nombre
 * del responsable; el teléfono es el del remitente (lo fija el sistema en el
 * constructor). La propuesta queda como borrador; el usuario confirma con el
 * botón y el backend registra (RegistrationButtonHandler). Ni la IA ni esta
 * tool registran, aprueban o activan talleres.
 */
class GuestTools implements AgentTools
{
    public const PROPOSE_REGISTRATION = 'propose_workshop_registration';

    /** Únicos argumentos aceptados; cualquier otro (teléfono, estado, permisos…) se descarta. */
    public const FIELDS = ['workshop_name', 'city', 'person_name'];

    public const PREVIEW_FAILED_NOTICE = '⚠️ La vista previa con los botones no llegó, así que el registro NO se ha hecho. Escríbeme de nuevo en unos minutos para reenviarla.';

    /** Nonce de la propuesta hecha en esta respuesta, pendiente de enviar su vista previa. */
    private ?string $proposedNonce = null;

    public function __construct(
        private readonly string $phone,
        private readonly WorkshopRegistrationService $registrations,
        private readonly RegistrationButtonHandler $buttons,
    ) {}

    public function definitions(): array
    {
        return [
            ToolResult::fn(self::PROPOSE_REGISTRATION,
                'Propone el registro de un taller con los datos que dio el usuario. NO registra: el sistema envía una vista previa con botones y el taller solo se registra si el usuario pulsa «Confirmar».', [
                    'type' => 'object',
                    'properties' => [
                        'workshop_name' => ['type' => 'string', 'description' => 'Nombre del taller (3 a 100 caracteres).'],
                        'city' => ['type' => 'string', 'description' => 'Ciudad del taller (2 a 100 caracteres).'],
                        'person_name' => ['type' => 'string', 'description' => 'Nombre de la persona responsable (2 a 100 caracteres).'],
                    ],
                    'required' => self::FIELDS,
                    'additionalProperties' => false,
                ]),
        ];
    }

    public function instructions(): string
    {
        $rules = <<<'TXT'
### REGISTRO DE TALLERES
- Si el usuario quiere registrar su taller, pide SOLO: nombre del taller, ciudad y nombre del responsable. No pidas el teléfono: se usa el número de WhatsApp desde el que escribe. No pidas ni envíes estado, permisos, aprobación ni otros datos.
- Con los tres datos, usa propose_workshop_registration. Tú NO registras: el sistema envía una vista previa con los botones Confirmar, Corregir y Cancelar, y el registro se hace SOLO cuando el usuario pulsa «Confirmar». No afirmes que llegó la vista previa; dile que la revise.
- Nunca digas que el taller quedó registrado, aprobado o activo. Tras confirmar, la solicitud queda pendiente de revisión por el equipo de la plataforma.
- Para corregir, el usuario pulsa «Corregir» y te envía los cambios; entonces vuelve a usar propose_workshop_registration con los TRES datos (los que no cambian, iguales). Si cambia un dato antes de pulsar un botón, también vuelve a proponer: la vista previa anterior deja de valer.
- Si la tool devuelve un error, explícalo con su mensaje y pide solo lo necesario. Si es pending_exists, informa que ya tiene una solicitud pendiente de revisión y no inicies otra.
- Fuera del registro de talleres no tienes acceso a registros: no puedes consultar ni modificar datos.
TXT;

        return implode("\n\n", array_filter([$rules, $this->stateSection()]));
    }

    public function execute(string $name, string $argumentsJson): array
    {
        if ($name !== self::PROPOSE_REGISTRATION) {
            return ToolResult::error('unknown_tool', "Tool desconocida: {$name}");
        }

        $args = ToolResult::decode($argumentsJson);

        if ($args === null) {
            return ToolResult::error('invalid_arguments', 'Argumentos inválidos.');
        }

        try {
            $draft = $this->registrations->propose($this->phone, array_intersect_key($args, array_flip(self::FIELDS)));
        } catch (RegistrationException $e) {
            return ToolResult::error($e->errorCode, $e->getMessage(), $e->errors);
        }

        $this->proposedNonce = $draft['nonce'];

        return ToolResult::ok([
            'status' => 'preview_pending_confirmation',
            'registered' => false,
            'data' => $draft['data'],
            'message' => 'Propuesta guardada. El sistema enviará la vista previa con los botones Confirmar, Corregir y Cancelar. No hay ningún taller registrado hasta que el usuario pulse «Confirmar».',
        ]);
    }

    /** Envía la vista previa de la propuesta de esta respuesta (la vigente). */
    public function finish(): ?string
    {
        if ($this->proposedNonce === null) {
            return null;
        }

        $nonce = $this->proposedNonce;
        $this->proposedNonce = null;
        $draft = $this->registrations->draftFor($this->phone);

        if ($draft === null || $draft['nonce'] !== $nonce || $draft['status'] !== WorkshopRegistrationService::STATUS_PROPOSED) {
            return null;
        }

        return $this->buttons->sendPreview($draft, $this->phone) ? null : self::PREVIEW_FAILED_NOTICE;
    }

    /** Estado actual del registro de ESTE remitente, para que la IA no repita ni invente. */
    private function stateSection(): ?string
    {
        $pending = Store::awaitingReview()->registeredByPhone($this->phone)->latest('id')->first();

        if ($pending) {
            return "### SOLICITUD PENDIENTE DE REVISIÓN\nEste número ya registró el taller «{$pending->name}»; está pendiente de revisión. No propongas otro registro.";
        }

        $draft = $this->registrations->draftFor($this->phone);

        if ($draft === null) {
            return null;
        }

        $d = $draft['data'];
        $data = "taller «{$d['workshop_name']}», ciudad «{$d['city']}», responsable «{$d['person_name']}»";

        return $draft['status'] === WorkshopRegistrationService::STATUS_EDITING
            ? "### REGISTRO EN CORRECCIÓN\nEl usuario pulsó «Corregir» sobre: {$data}. Pídele qué quiere cambiar y vuelve a proponer con los tres datos."
            : "### PROPUESTA DE REGISTRO PENDIENTE\nVista previa enviada (sin confirmar): {$data}. El usuario debe pulsar Confirmar, Corregir o Cancelar.";
    }
}
