<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    | Configuración GLOBAL de WhatsApp: una Meta App, un webhook y un ÚNICO
    | número central para toda la plataforma. Las credenciales del número
    | viven aquí (.env), no en la base de datos; las columnas stores.wa_* son
    | heredadas y no se usan.
    */
    'whatsapp' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'verify_token' => env('META_VERIFY_TOKEN'),
        'graph_version' => env('META_GRAPH_VERSION', 'v20.0'),

        // Número central (Meta > WhatsApp Manager > Números de teléfono).
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        // Número visible, solo dígitos con código de país.
        'display_phone' => env('WHATSAPP_DISPLAY_PHONE'),

        // Minutos de inactividad tras los cuales se vuelve a pedir el
        // contexto a un teléfono con varios contextos disponibles.
        'context_ttl_minutes' => (int) env('WHATSAPP_CONTEXT_TTL_MINUTES', 720),

        // Límite de mensajes procesados por IA por contacto (teléfono). Los
        // que lo exceden no se descartan: se difieren hasta que haya cupo
        // (ProcessWhatsAppMessage).
        'contact_rate_limit_max' => (int) env('WHATSAPP_CONTACT_RATE_LIMIT_MAX', 30),
        'contact_rate_limit_minutes' => (int) env('WHATSAPP_CONTACT_RATE_LIMIT_MINUTES', 1),

        // Plazo máximo, desde que llega, para atender un mensaje (esperas por
        // otro mensaje del mismo contacto, límite por contacto o worker
        // detenido). Pasado el plazo el job falla y queda en failed_jobs.
        'message_retry_minutes' => (int) env('WHATSAPP_MESSAGE_RETRY_MINUTES', 30),
    ],

    // Fotografías de órdenes de trabajo recibidas por WhatsApp.
    'workshop_photos' => [
        // Tamaño máximo por foto (bytes, tamaño real del archivo descargado).
        'max_bytes' => (int) env('WORKSHOP_PHOTO_MAX_BYTES', 10 * 1024 * 1024),
        // Días que una foto puede quedar pendiente antes de vencer y borrarse.
        'pending_days' => (int) env('WORKSHOP_PHOTO_PENDING_DAYS', 7),
        // Minutos entre fotos seguidas del mismo gestor para tratarlas como un solo envío.
        'batch_minutes' => (int) env('WORKSHOP_PHOTO_BATCH_MINUTES', 3),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
