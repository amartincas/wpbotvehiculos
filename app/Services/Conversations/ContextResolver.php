<?php

namespace App\Services\Conversations;

use App\Models\WhatsAppSession;
use App\Services\Identity\IdentityService;
use Illuminate\Support\Facades\Log;

/**
 * Decide en qué contexto se procesa un mensaje entrante.
 *
 * - Los contextos posibles los calcula IdentityService en CADA mensaje: un
 *   contexto activo que dejó de estar permitido (p. ej. suscripción vencida
 *   o encargado desactivado) ya no se usa.
 * - Un solo contexto posible → se usa directamente.
 * - Varios → se usa el activo de la sesión si sigue vigente; si no, el
 *   mensaje queda en espera y se pide selección por WhatsApp.
 * - Una selección se valida contra los contextos permitidos: un id
 *   manipulado o de un taller ajeno se rechaza.
 */
class ContextResolver
{
    /** Mensajes en espera conservados mientras se elige contexto. */
    public const MAX_PENDING = 5;

    /** Texto que pide volver a elegir contexto. */
    public const SWITCH_COMMAND = 'CAMBIAR';

    public function __construct(private readonly IdentityService $identity) {}

    public function resolve(string $phone, InboundMessage $message): ContextResolution
    {
        $identity = $this->identity->resolve($phone);
        $options = $this->identity->availableContexts($identity);
        $session = WhatsAppSession::forPhone($phone);
        $pending = array_map(fn (array $m) => InboundMessage::fromArray($m), $session->pending_messages ?? []);

        if (($key = $message->selectedContextKey()) !== null) {
            $context = $this->identity->authorizeContext($identity, $key);

            if (!$context) {
                Log::warning('CONTEXT_SELECTION_REJECTED', ['message_id' => $message->wamid, 'options' => count($options)]);

                return new ContextResolution(ContextResolution::INVALID_SELECTION, options: $options);
            }

            $this->activate($session, $context);

            return new ContextResolution(ContextResolution::SELECTED, $context, $options, $pending);
        }

        if (count($options) === 1) {
            $this->activate($session, $options[0]);

            return new ContextResolution(ContextResolution::RESOLVED, $options[0], $options, $pending);
        }

        if ($this->isSwitchCommand($message)) {
            $session->forceFill(['active_context_key' => null, 'context_expires_at' => null, 'pending_messages' => null])->save();

            return new ContextResolution(ContextResolution::SELECTION_REQUIRED, options: $options);
        }

        $active = $session->active_context_key && $session->context_expires_at?->isFuture()
            ? $this->identity->authorizeContext($identity, $session->active_context_key)
            : null;

        if ($active) {
            $this->activate($session, $active);

            return new ContextResolution(ContextResolution::RESOLVED, $active, $options, $pending);
        }

        $pending[] = $message;
        $session->forceFill([
            'active_context_key' => null,
            'context_expires_at' => null,
            'pending_messages' => array_map(fn (InboundMessage $m) => $m->toArray(), array_slice($pending, -self::MAX_PENDING)),
        ])->save();

        return new ContextResolution(ContextResolution::SELECTION_REQUIRED, options: $options);
    }

    private function activate(WhatsAppSession $session, ConversationContext $context): void
    {
        $session->forceFill([
            'active_context_key' => $context->key(),
            'context_expires_at' => now()->addMinutes(max(1, (int) config('services.whatsapp.context_ttl_minutes', 720))),
            'pending_messages' => null,
        ])->save();
    }

    private function isSwitchCommand(InboundMessage $message): bool
    {
        return $message->type === 'text' && mb_strtoupper(trim((string) $message->body)) === self::SWITCH_COMMAND;
    }
}
