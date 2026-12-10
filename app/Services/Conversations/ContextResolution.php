<?php

namespace App\Services\Conversations;

/** Resultado de resolver el contexto de un mensaje entrante. */
final class ContextResolution
{
    /** Contexto único o activo vigente: procesar el mensaje. */
    public const RESOLVED = 'resolved';
    /** El mensaje fue una selección válida del menú. */
    public const SELECTED = 'selected';
    /** Varios contextos posibles y ninguno activo: enviar el menú. */
    public const SELECTION_REQUIRED = 'selection_required';
    /** Selección de un contexto que el teléfono no puede usar. */
    public const INVALID_SELECTION = 'invalid_selection';

    /**
     * @param  list<ConversationContext>  $options
     * @param  list<InboundMessage>  $pending  mensajes en espera a procesar en el contexto, en orden
     */
    public function __construct(
        public readonly string $status,
        public readonly ?ConversationContext $context = null,
        public readonly array $options = [],
        public readonly array $pending = [],
    ) {}

    public function hasContext(): bool
    {
        return $this->context !== null;
    }
}
