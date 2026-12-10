<?php

namespace App\Services;

use App\Support\LogContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Cliente de la WhatsApp Cloud API para el NÚMERO CENTRAL de la plataforma.
 * Las credenciales vienen de config('services.whatsapp') (.env); las
 * columnas stores.wa_* son heredadas y no se usan.
 *
 * Ningún método registra destinatarios ni contenido en los logs.
 */
class WhatsAppService
{
    /** Límites de la Cloud API para mensajes interactivos. */
    public const MAX_BUTTONS = 3;
    public const MAX_BUTTON_TITLE = 20;
    public const MAX_LIST_ROWS = 10;
    public const MAX_ROW_TITLE = 24;
    public const MAX_ROW_DESCRIPTION = 72;
    public const MAX_INTERACTIVE_BODY = 1024;

    /** URL base de la Graph API (versión global de la Meta App). */
    public static function graphUrl(string $path): string
    {
        $version = config('services.whatsapp.graph_version', 'v20.0');

        return "https://graph.facebook.com/{$version}/" . ltrim($path, '/');
    }

    /** El número central tiene lo mínimo para usar la Cloud API. */
    public static function isConfigured(): bool
    {
        return filled(config('services.whatsapp.phone_number_id')) && filled(config('services.whatsapp.access_token'));
    }

    private static function ensureCredentials(string $operation): bool
    {
        if (self::isConfigured()) {
            return true;
        }

        Log::warning('WhatsApp: número central sin configurar, operación omitida', ['operation' => $operation]);

        return false;
    }

    /**
     * Envía un mensaje de texto libre (solo válido dentro de la ventana de
     * 24 h del contacto; fuera de ella Meta lo rechaza).
     *
     * @param int|null $messageId Mensaje local (whatsapp_messages) para seguir su estado
     */
    public static function sendMessage(string $to, string $message, ?int $messageId = null): bool
    {
        return self::send($to, [
            'type' => 'text',
            'text' => ['body' => $message],
        ], 'sendMessage', $messageId);
    }

    /**
     * Envía una plantilla registrada en la WABA central. Este método no
     * verifica la aprobación en Meta: quien lo llama debe usar solo
     * plantillas con meta_status 'approved' (WhatsAppTemplate::approved()).
     *
     * @param array $variables Valores ordenados para {{1}}, {{2}}, …
     */
    public static function sendTemplateMessage(
        string $to,
        string $templateName,
        string $languageCode,
        array $variables = [],
        ?int $messageId = null,
    ): bool {
        $template = [
            'name' => $templateName,
            'language' => ['code' => $languageCode],
        ];

        // Un components vacío es un error de validación en Meta.
        if ($variables !== []) {
            $template['components'] = [[
                'type' => 'body',
                'parameters' => array_map(fn ($value) => ['type' => 'text', 'text' => (string) $value], array_values($variables)),
            ]];
        }

        return self::send($to, ['type' => 'template', 'template' => $template], 'sendTemplateMessage', $messageId, [
            'template_name' => $templateName,
            'language' => $languageCode,
            'variable_count' => count($variables),
        ]);
    }

    /**
     * Mensaje interactivo con hasta 3 botones de respuesta. La respuesta
     * llega al webhook como interactive.button_reply con el id elegido.
     *
     * @param array<string, string> $buttons id => título (máx. 20 caracteres)
     */
    public static function sendButtons(string $to, string $body, array $buttons, ?int $messageId = null): bool
    {
        if ($buttons === [] || count($buttons) > self::MAX_BUTTONS) {
            throw new \InvalidArgumentException('Se requieren entre 1 y ' . self::MAX_BUTTONS . ' botones.');
        }

        $replyButtons = [];
        foreach ($buttons as $id => $title) {
            $replyButtons[] = ['type' => 'reply', 'reply' => [
                'id' => (string) $id,
                'title' => mb_strimwidth($title, 0, self::MAX_BUTTON_TITLE, '…'),
            ]];
        }

        return self::send($to, ['type' => 'interactive', 'interactive' => [
            'type' => 'button',
            'body' => ['text' => mb_strimwidth($body, 0, self::MAX_INTERACTIVE_BODY, '…')],
            'action' => ['buttons' => $replyButtons],
        ]], 'sendButtons', $messageId, ['options' => count($buttons)]);
    }

    /**
     * Mensaje interactivo de lista (hasta 10 filas). La respuesta llega al
     * webhook como interactive.list_reply con el id elegido.
     *
     * @param array<string, string> $rows id => título; títulos largos se recortan
     *                                    y el texto completo va en la descripción
     */
    public static function sendList(string $to, string $body, string $buttonLabel, array $rows, ?int $messageId = null): bool
    {
        if ($rows === [] || count($rows) > self::MAX_LIST_ROWS) {
            throw new \InvalidArgumentException('Se requieren entre 1 y ' . self::MAX_LIST_ROWS . ' filas.');
        }

        $listRows = [];
        foreach ($rows as $id => $title) {
            $row = ['id' => (string) $id, 'title' => mb_strimwidth($title, 0, self::MAX_ROW_TITLE, '…')];

            if (mb_strlen($title) > self::MAX_ROW_TITLE) {
                $row['description'] = mb_strimwidth($title, 0, self::MAX_ROW_DESCRIPTION, '…');
            }

            $listRows[] = $row;
        }

        return self::send($to, ['type' => 'interactive', 'interactive' => [
            'type' => 'list',
            'body' => ['text' => mb_strimwidth($body, 0, self::MAX_INTERACTIVE_BODY, '…')],
            'action' => [
                'button' => mb_strimwidth($buttonLabel, 0, self::MAX_BUTTON_TITLE, '…'),
                'sections' => [['title' => mb_strimwidth($buttonLabel, 0, self::MAX_ROW_TITLE, '…'), 'rows' => $listRows]],
            ],
        ]], 'sendList', $messageId, ['options' => count($rows)]);
    }

    /** Imagen por URL pública (sin uso actual; disponible para informes). */
    public static function sendWhatsAppImage(string $to, string $imageUrl, ?string $caption = null): bool
    {
        $image = ['link' => $imageUrl];

        if ($caption) {
            $image['caption'] = $caption;
        }

        return self::send($to, ['type' => 'image', 'image' => $image], 'sendWhatsAppImage');
    }

    /**
     * Envío común por el número central. Registra estado y WAMID del mensaje
     * local; los logs llevan solo metadatos.
     */
    private static function send(string $to, array $message, string $operation, ?int $messageId = null, array $logContext = []): bool
    {
        if (!self::ensureCredentials($operation)) {
            if ($messageId !== null) {
                WhatsAppStatusTracker::setStatusForMessage($messageId, 'failed');
            }

            return false;
        }

        try {
            if ($messageId !== null) {
                WhatsAppStatusTracker::markPending($messageId);
            }

            $response = Http::withToken((string) config('services.whatsapp.access_token'))
                ->timeout(15)
                ->post(self::graphUrl(config('services.whatsapp.phone_number_id') . '/messages'), [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $to,
                    ...$message,
                ]);

            if (!$response->successful()) {
                if ($messageId !== null) {
                    WhatsAppStatusTracker::setStatusForMessage($messageId, 'failed');
                }

                Log::warning('WhatsApp send failed', [
                    'operation' => $operation,
                    'message_id' => $messageId,
                    'status' => $response->status(),
                    'meta_error' => LogContext::metaApiError($response->json()),
                    ...$logContext,
                ]);

                return false;
            }

            $wamid = data_get($response->json(), 'messages.0.id');
            if ($messageId !== null && $wamid) {
                WhatsAppStatusTracker::trackWamid($messageId, $wamid);
                \App\Models\WhatsAppMessage::whereKey($messageId)->update(['wamid' => $wamid]);
            }

            Log::debug('WhatsApp message sent', ['operation' => $operation, 'message_id' => $messageId, ...$logContext]);

            return true;
        } catch (\Exception $e) {
            if ($messageId !== null) {
                WhatsAppStatusTracker::setStatusForMessage($messageId, 'failed');
            }

            Log::error('WhatsApp send error', [
                'operation' => $operation,
                'message_id' => $messageId,
                ...LogContext::exception($e),
            ]);

            return false;
        }
    }

    /**
     * Prueba credenciales contra la Graph API (GET del phone_number_id).
     *
     * @return array{success: bool, message: string}
     */
    public static function testConnection(string $phoneNumberId, string $accessToken): array
    {
        try {
            $response = Http::withToken($accessToken)->timeout(10)->get(self::graphUrl($phoneNumberId));

            if ($response->successful()) {
                return [
                    'success' => true,
                    'message' => 'Conexión correcta. Número: ' . ($response->json('display_phone_number') ?? 'desconocido'),
                ];
            }

            return [
                'success' => false,
                'message' => 'Conexión fallida: ' . ($response->json('error.message') ?? 'error desconocido de Meta'),
            ];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => 'No se pudo probar la conexión: ' . class_basename($e)];
        }
    }

    /** Prueba las credenciales del número central configurado. */
    public static function testPlatformConnection(): array
    {
        if (!self::isConfigured()) {
            return ['success' => false, 'message' => 'Faltan WHATSAPP_PHONE_NUMBER_ID o WHATSAPP_ACCESS_TOKEN.'];
        }

        return self::testConnection((string) config('services.whatsapp.phone_number_id'), (string) config('services.whatsapp.access_token'));
    }

    /**
     * Descarga un archivo de WhatsApp al disco local (privado).
     *
     * @return string|null Ruta relativa en el disco local, o null si falló
     */
    public static function downloadMedia(string $mediaId, ?string $mimeType = null, string $directory = 'whatsapp_media'): ?string
    {
        if (!self::ensureCredentials('downloadMedia')) {
            return null;
        }

        $token = (string) config('services.whatsapp.access_token');

        try {
            $urlResponse = Http::withToken($token)->timeout(30)->get(self::graphUrl($mediaId));
            $downloadUrl = $urlResponse->successful() ? $urlResponse->json('url') : null;

            if (!$downloadUrl) {
                Log::error('Failed to retrieve WhatsApp media URL', [
                    'media_id' => $mediaId,
                    'status' => $urlResponse->status(),
                    'meta_error' => LogContext::metaApiError($urlResponse->json()),
                ]);

                return null;
            }

            $mediaResponse = Http::withToken($token)->timeout(60)->get($downloadUrl);

            if ($mediaResponse->failed()) {
                Log::error('Failed to download WhatsApp media content', [
                    'media_id' => $mediaId,
                    'status' => $mediaResponse->status(),
                ]);

                return null;
            }

            $contentType = (string) ($mediaResponse->header('Content-Type') ?: $mimeType);
            $extension = match (true) {
                str_contains($contentType, 'mpeg') || str_contains($contentType, 'mp3') => 'mp3',
                str_contains($contentType, 'mp4') || str_contains($contentType, 'm4a') => 'm4a',
                str_contains($contentType, 'jpeg') || str_contains($contentType, 'jpg') => 'jpg',
                str_contains($contentType, 'png') => 'png',
                str_contains($contentType, 'webp') => 'webp',
                str_contains($contentType, 'pdf') => 'pdf',
                default => 'ogg',
            };

            $relativePath = trim($directory, '/') . "/{$mediaId}.{$extension}";

            if (!Storage::disk('local')->put($relativePath, $mediaResponse->body())) {
                Log::error('Failed to save WhatsApp media to disk', ['media_id' => $mediaId]);

                return null;
            }

            Log::info('WhatsApp media downloaded successfully', ['media_id' => $mediaId, 'relative_path' => $relativePath]);

            return $relativePath;
        } catch (\Exception $e) {
            Log::error('Error downloading WhatsApp media', ['media_id' => $mediaId, ...LogContext::exception($e)]);

            return null;
        }
    }

    /**
     * Normaliza el texto de una respuesta antes de enviarla: conserva los
     * saltos de línea (listas, resúmenes) y solo colapsa espacios repetidos y
     * líneas vacías de más.
     */
    public static function normalizeReplyText(string $text): string
    {
        $clean = preg_replace('/[ \t]+/', ' ', $text);
        $clean = preg_replace('/ *\n */', "\n", $clean);

        return trim(preg_replace('/\n{3,}/', "\n\n", $clean));
    }
}
