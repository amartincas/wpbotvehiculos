<?php

return [
    /**
     * Agente de pedidos (IA + tools). Ambos proveedores usan el formato de
     * Chat Completions de OpenAI con function calling, así que cualquier
     * endpoint compatible sirve (OpenAI, xAI/Grok, Gemini vía su endpoint
     * OpenAI-compatible, etc.).
     *
     * primary.api_key vacío → se usa la API key de la configuración de
     * plataforma (panel) si su proveedor es OpenAI.
     * fallback sin api_key o sin modelo → no hay fallback.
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
            'name' => env('AI_FALLBACK_NAME', 'xai'),
            'base_url' => env('AI_FALLBACK_BASE_URL', 'https://api.x.ai/v1'),
            'api_key' => env('AI_FALLBACK_API_KEY'),
            'model' => env('AI_FALLBACK_MODEL'),
            'timeout' => (int) env('AI_FALLBACK_TIMEOUT', 25),
        ],
        // Rondas máximas de tool calls por mensaje del cliente.
        'max_tool_rounds' => (int) env('AI_MAX_TOOL_ROUNDS', 5),
    ],

    /**
     * Available AI models for each provider.
     * Define models as comma-separated values in .env
     * e.g., AI_MODELS_OPENAI=gpt-4o,gpt-4o-mini
     */
    'models' => [
        'openai' => array_filter(array_map('trim', explode(',', env('AI_MODELS_OPENAI', 'gpt-4o,gpt-4o-mini')))),
        'grok' => array_filter(array_map('trim', explode(',', env('AI_MODELS_GROK', 'grok-beta')))),
        'gemini' => array_filter(array_map('trim', explode(',', env('AI_MODELS_GEMINI', 'gemini-2.5-flash,gemini-2.5-pro,gemini-3-flash-preview')))),   
    ],

    /**
     * Provider options for Select dropdowns
     *
     * This avoids storing closures in config, which breaks config:caching.
     */
    'provider_options' => [
        'openai' => array_combine(
            array_filter(array_map('trim', explode(',', env('AI_MODELS_OPENAI', 'gpt-4o,gpt-4o-mini')))),
            array_filter(array_map('trim', explode(',', env('AI_MODELS_OPENAI', 'gpt-4o,gpt-4o-mini'))))
        ) ?: [],
        'grok' => array_combine(
            array_filter(array_map('trim', explode(',', env('AI_MODELS_GROK', 'grok-beta')))),
            array_filter(array_map('trim', explode(',', env('AI_MODELS_GROK', 'grok-beta'))))
        ) ?: [],
        'gemini' => array_combine(
            array_filter(array_map('trim', explode(',', env('AI_MODELS_GEMINI', 'gemini-2.5-flash,gemini-2.5-pro,gemini-3-flash-preview')))),
            array_filter(array_map('trim', explode(',', env('AI_MODELS_GEMINI', 'gemini-2.5-flash,gemini-2.5-pro,gemini-3-flash-preview'))))
        ) ?: [],
    ],
];
