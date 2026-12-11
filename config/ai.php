<?php

return [
    /**
     * Agente de pedidos (IA + tools). Ambos proveedores usan el formato de
     * Chat Completions de OpenAI con function calling, así que cualquier
     * endpoint compatible sirve (OpenAI, xAI/Grok, Gemini vía su endpoint
     * OpenAI-compatible, etc.).
     *
     * Cadena del agente (AIProviderFactory + FallbackAIProvider). Cada mensaje
     * empieza por el primero; una fuente que falla no se reintenta en las
     * demás rondas de tools de ese mismo mensaje:
     * 1. Panel (Configuración Plataforma): proveedor, modelo y API key
     *    completos, con el endpoint de `providers`.
     * 2. Este bloque `primary` del .env (si el panel falla o está incompleto).
     * 3. El bloque `fallback` del .env.
     * Se pasa al siguiente ante fallos del proveedor (credencial, modelo,
     * 429, 5xx, timeout, respuesta inválida), no ante solicitudes inválidas
     * (400/413/422).
     * El respaldo es siempre el del .env; sin api_key o modelo no hay
     * respaldo. Principal y respaldo del .env solo se usan si `name` es un
     * proveedor habilitado de `providers` con el mismo base_url (hoy solo
     * openai): un respaldo xai/grok/gemini queda deshabilitado.
     */
    'agent' => [
        'primary' => [
            'name' => env('AI_PRIMARY_NAME', 'openai'),
            'base_url' => env('AI_PRIMARY_BASE_URL', 'https://api.openai.com/v1'),
            'api_key' => env('AI_PRIMARY_API_KEY'),
            'model' => env('AI_PRIMARY_MODEL', 'gpt-4o-mini'),
            'timeout' => (int) env('AI_PRIMARY_TIMEOUT', 25),
        ],
        'fallback' => [
            'name' => env('AI_FALLBACK_NAME', 'openai'),
            'base_url' => env('AI_FALLBACK_BASE_URL', 'https://api.openai.com/v1'),
            'api_key' => env('AI_FALLBACK_API_KEY'),
            'model' => env('AI_FALLBACK_MODEL'),
            'timeout' => (int) env('AI_FALLBACK_TIMEOUT', 25),
        ],
        // Rondas máximas de tool calls por mensaje del cliente.
        'max_tool_rounds' => (int) env('AI_MAX_TOOL_ROUNDS', 5),
    ],

    /**
     * Proveedores seleccionables en Configuración Plataforma (panel). Todos
     * usan la API de Chat Completions compatible con OpenAI (function
     * calling), así que el agente los consume con OpenAICompatibleProvider:
     *
     * - openai: API nativa.
     * - grok:   xAI, API compatible con OpenAI.
     * - gemini: endpoint OpenAI-compatible de Google AI Studio.
     *
     * agent_compatible: el agente depende del ciclo completo de function
     * calling (tools + tool_choice, assistant con content null + tool_calls,
     * mensajes role=tool con tool_call_id). Solo se habilita un proveedor con
     * evidencia de ese ciclo contra su API real; validar una API key o un
     * modelo NO basta. Hoy solo OpenAI (proveedor del MVP). Grok y Gemini
     * quedan catalogados pero fuera del panel y de la ejecución hasta
     * verificarlos (ver ConversationAgent::loop y AIResponse).
     *
     * Un proveedor sin base_url, sin modelos o no compatible no se ofrece en
     * el panel ni se usa en ejecución. Modelos: lista separada por comas.
     */
    'providers' => [
        'openai' => [
            'label' => 'ChatGPT (OpenAI)',
            'agent_compatible' => true,
            'base_url' => env('AI_OPENAI_BASE_URL', 'https://api.openai.com/v1'),
            'models' => array_values(array_filter(array_map('trim', explode(',', (string) env('AI_MODELS_OPENAI', 'gpt-4o,gpt-4o-mini'))))),
        ],
        'grok' => [
            'label' => 'Grok (xAI)',
            'agent_compatible' => false,
            'base_url' => env('AI_GROK_BASE_URL', 'https://api.x.ai/v1'),
            'models' => array_values(array_filter(array_map('trim', explode(',', (string) env('AI_MODELS_GROK', 'grok-3-mini,grok-3'))))),
        ],
        'gemini' => [
            'label' => 'Gemini (Google)',
            'agent_compatible' => false,
            'base_url' => env('AI_GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta/openai'),
            'models' => array_values(array_filter(array_map('trim', explode(',', (string) env('AI_MODELS_GEMINI', 'gemini-2.5-flash,gemini-2.5-pro'))))),
        ],
    ],
];
