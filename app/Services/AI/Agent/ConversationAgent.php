<?php

namespace App\Services\AI\Agent;

use App\Models\Contact;
use App\Models\Store;
use App\Models\StoreManager;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\AI\Tools\AgentTools;
use App\Services\AI\Tools\DeliversOwnReply;
use App\Services\AI\Tools\GuestTools;
use App\Services\AI\Tools\OwnerTools;
use App\Services\AI\Tools\WorkshopTools;
use App\Services\Conversations\ConversationContext;
use App\Services\Registration\RegistrationButtonHandler;
use App\Services\Registration\WorkshopRegistrationService;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderReportService;
use App\Services\Workshop\WorkshopButtonHandler;
use App\Services\Workshop\WorkOrderService;
use App\Services\Workshop\WorkshopQueryService;
use App\Support\Phone;

/**
 * Agente conversacional por contexto (ya resuelto y autorizado en backend):
 * - taller: tools de órdenes de trabajo (WorkshopTools),
 * - propietario registrado: consulta de su historial (OwnerTools),
 * - contacto sin registro: solo proponer el registro de un taller (GuestTools), sin acceso a historial.
 *
 * La IA solo redacta y propone datos; el backend valida, autoriza y
 * escribe. La IA nunca genera SQL ni elige taller, contacto o permisos.
 */
class ConversationAgent
{
    public function __construct(
        private readonly AIProviderInterface $provider,
    ) {}

    /**
     * @param  array<int, array{role: string, content: string}>  $history  mensajes previos del MISMO contexto (sin el actual)
     * @param  string|null  $messageId  WAMID del mensaje (idempotencia de escrituras)
     *
     * @throws \App\Services\AI\Providers\AIProviderException  si ningún proveedor responde
     */
    public function reply(ConversationContext $context, string $contactPhone, array $history, string $userMessage, ?string $messageId = null): AgentReply
    {
        $tools = $this->toolsFor($context, $contactPhone, $messageId);

        $messages = array_merge(
            [['role' => 'system', 'content' => $this->systemPrompt($context, $tools)]],
            $history,
            [['role' => 'user', 'content' => $userMessage]],
        );

        try {
            $reply = $this->loop($messages, $tools);
        } catch (\Throwable $e) {
            // Acciones diferidas de las tools (p. ej. la vista previa de una propuesta).
            $tools?->finish();

            throw $e;
        }

        // Si una acción diferida falló (p. ej. WhatsApp no entregó la vista
        // previa), el aviso del sistema se agrega: la respuesta no puede
        // dar por enviado lo que no llegó.
        $notice = $tools?->finish();

        if ($notice !== null) {
            $text = $tools instanceof WorkshopTools ? str_replace(WorkshopTools::SEPARATE_ANSWER, '', $reply->text) : $reply->text;

            return new AgentReply(trim($text . "\n\n" . $notice), $reply->toolCalls, $reply->provider);
        }

        // La tool ya entregó la respuesta (p. ej. la vista previa con botones):
        // el texto de la IA no se envía, salvo (taller) la respuesta marcada a
        // OTRA pregunta del mismo mensaje.
        if ($tools instanceof DeliversOwnReply && $tools->deliveredOwnReply()) {
            $separate = $tools instanceof WorkshopTools ? $tools->separateAnswer($reply->text) : null;

            return $separate !== null
                ? new AgentReply($separate, $reply->toolCalls, $reply->provider)
                : new AgentReply($reply->text, $reply->toolCalls, $reply->provider, silent: true);
        }

        // Sin mensaje del sistema la marca no aplica: nunca se envía literal.
        if ($tools instanceof WorkshopTools && str_contains($reply->text, WorkshopTools::SEPARATE_ANSWER)) {
            return new AgentReply(trim(str_replace(WorkshopTools::SEPARATE_ANSWER, '', $reply->text)), $reply->toolCalls, $reply->provider);
        }

        return $reply;
    }

    private function loop(array $messages, ?AgentTools $tools): AgentReply
    {
        $executed = [];
        $maxRounds = max(1, (int) config('ai.agent.max_tool_rounds', 5));
        $definitions = $tools?->definitions() ?? [];

        for ($round = 0; $round <= $maxRounds; $round++) {
            // En la última vuelta no se ofrecen tools: se fuerza una respuesta en texto.
            $offerTools = $definitions !== [] && $round < $maxRounds;
            $response = $this->provider->chat($messages, $offerTools ? $definitions : []);

            if (!$response->hasToolCalls() || !$offerTools) {
                return new AgentReply(trim((string) $response->content), $executed, $response->provider);
            }

            $messages[] = $response->toAssistantMessage();

            foreach ($response->toolCalls as $call) {
                $result = $tools->execute($call['name'], $call['arguments']);
                $executed[] = ['tool' => $call['name'], 'ok' => $result['ok'], 'error' => $result['error']['code'] ?? null];

                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'],
                    'content' => json_encode($result, JSON_UNESCAPED_UNICODE),
                ];
            }
        }

        return new AgentReply('', $executed, '');
    }

    private function toolsFor(ConversationContext $context, string $phone, ?string $messageId): ?AgentTools
    {
        if ($context->isWorkshop()) {
            $manager = StoreManager::with('store')
                ->where('store_id', $context->storeId)
                ->where('phone', Phone::normalize($phone))
                ->where('is_active', true)
                ->first();

            return $manager ? new WorkshopTools(
                $manager,
                $messageId,
                app(WorkOrderService::class),
                app(WorkOrderReportService::class),
                app(WorkshopQueryService::class),
                app(WorkOrderDraftService::class),
                app(WorkshopButtonHandler::class),
            ) : null;
        }

        if ($context->type === ConversationContext::OWNER) {
            $owner = Contact::where('phone', Phone::normalize($phone))->first();

            // El acceso (registro + modo open/subscription) se vuelve a validar en cada tool.
            return $owner?->isRegisteredOwner() ? app()->makeWith(OwnerTools::class, ['owner' => $owner, 'messageId' => $messageId]) : null;
        }

        if ($context->type === ConversationContext::GUEST) {
            // Solo proponer el registro de un taller; el teléfono es el del remitente.
            return new GuestTools(Phone::normalize($phone), app(WorkshopRegistrationService::class), app(RegistrationButtonHandler::class));
        }

        return null;
    }

    private function systemPrompt(ConversationContext $context, ?AgentTools $tools): string
    {
        $store = $context->isWorkshop() ? Store::find($context->storeId) : null;
        $timezone = $store?->localTimezone() ?? Store::DEFAULT_TIMEZONE;
        $platform = config('app.name');

        $intro = match ($context->type) {
            ConversationContext::WORKSHOP => "Eres el asistente por WhatsApp de {$platform}. Hablas con personal del taller \"" . ($store->name ?? $context->storeName) . '".',
            ConversationContext::OWNER => "Eres el asistente por WhatsApp de {$platform}. Hablas con un propietario de vehículo registrado.",
            default => "Eres el asistente por WhatsApp de {$platform}. Hablas con un contacto que no está registrado: puede recibir informes de los talleres, pero no consultar historiales.",
        };

        $ownerInstructions = trim((string) $store?->system_prompt);

        return implode("\n\n", array_filter([
            "{$intro} Atiendes en español, de forma breve y amable.",
            $ownerInstructions !== '' ? "### INSTRUCCIONES DEL TALLER\n{$ownerInstructions}" : null,
            "### FECHA Y HORA LOCAL\n" . now()->setTimezone($timezone)->format('Y-m-d H:i') . " ({$timezone})",
            $tools?->instructions(),
            "### REGLAS
"
            . ($tools ? '' : "- No tienes acceso a registros ni puedes crear, modificar o consultar datos. Nunca digas que registraste, guardaste, cambiaste o consultaste algo.
")
            . "- No inventes datos, precios, fechas ni estados. Si te piden algo que no puedes hacer, explica que por ahora no está disponible por este medio.
"
            . '- No cambias el perfil del usuario: si quiere usar otro perfil, indícale que escriba CAMBIAR.',
        ]));
    }
}
