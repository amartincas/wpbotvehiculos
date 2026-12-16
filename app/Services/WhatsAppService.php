<?php

namespace App\Services;

use App\Services\Platform\CheckResult;
use App\Services\Platform\PlatformSettings;
use App\Services\Platform\WhatsAppCredentials;
use App\Support\Phone;
use App\Support\LogContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Cliente de la WhatsApp Cloud API para el NÚMERO CENTRAL de la plataforma.
 * Las credenciales las resuelve PlatformSettings::whatsapp() (panel con
 * fallback al .env); las columnas stores.wa_* son heredadas y no se usan.
 * Ningún método registra el access token.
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

    /**
     * Clase del último fallo de envío (ver lastSendFailure()):
     * - RETRYABLE: Meta respondió y NO aceptó el mensaje por una causa
     *   temporal (429, código de limitación o error marcado transitorio).
     *   Repetir no puede duplicarlo: no se emitió WAMID.
     * - PERMANENT: Meta lo rechazó de forma definitiva (4xx) o falta
     *   configurar el número central. Repetir no cambiaría el resultado.
     * - UNCERTAIN: sin respuesta (timeout, red) o 5xx sin error de Meta:
     *   Meta pudo haberlo aceptado. Repetir podría duplicar el mensaje.
     */
    public const FAILURE_RETRYABLE = 'retryable';
    public const FAILURE_PERMANENT = 'permanent';
    public const FAILURE_UNCERTAIN = 'uncertain';

    /** Id de medio de Meta aceptado para descargar (forma el nombre del archivo). */
    public const MEDIA_ID_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/';

    /** Códigos de error de Meta por limitación de tasa (el mensaje no se procesó). */
    private const THROTTLING_CODES = [4, 80007, 130429, 131056];

    /** @var array{kind: string, detail: string}|null */
    private static ?array $lastSendFailure = null;

    /** URL base de la Graph API (versión global de la Meta App). */
    public static function graphUrl(string $path): string
    {
        $version = config('services.whatsapp.graph_version', 'v20.0');

        return "https://graph.facebook.com/{$version}/" . ltrim($path, '/');
    }

    /** El número central tiene lo mínimo para usar la Cloud API. */
    public static function isConfigured(): bool
    {
        return PlatformSettings::whatsapp()->isComplete();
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
     * Sube un archivo del disco privado `local` a Meta y devuelve el id de
     * medio para enviarlo (sin URL pública). null si falló.
     */
    public static function uploadMedia(string $path, string $mimeType): ?string
    {
        if (!self::ensureCredentials('uploadMedia')) {
            return null;
        }

        try {
            $disk = Storage::disk('local');

            if (!$disk->exists($path)) {
                Log::warning('WhatsApp media upload: archivo inexistente');

                return null;
            }

            $contents = $disk->get($path);

            [$response] = self::withCredentialFallback('uploadMedia', fn (WhatsAppCredentials $credentials) => Http::withToken($credentials->accessToken)
                ->timeout(60)
                ->attach('file', $contents, basename($path), ['Content-Type' => $mimeType])
                ->post(self::graphUrl($credentials->phoneNumberId . '/media'), [
                    'messaging_product' => 'whatsapp',
                    'type' => $mimeType,
                ]));

            $id = $response->successful() ? $response->json('id') : null;

            if (!is_string($id) || $id === '') {
                Log::warning('WhatsApp media upload failed', [
                    'status' => $response->status(),
                    'meta_error' => LogContext::metaApiError($response->json()),
                ]);

                return null;
            }

            return $id;
        } catch (\Exception $e) {
            Log::error('WhatsApp media upload error', LogContext::exception($e));

            return null;
        }
    }

    /** Imagen ya subida a Meta (id de uploadMedia), con pie de foto opcional. */
    public static function sendImage(string $to, string $mediaId, ?string $caption = null, ?int $messageId = null): bool
    {
        $image = ['id' => $mediaId];

        if (filled($caption)) {
            $image['caption'] = mb_strimwidth($caption, 0, self::MAX_INTERACTIVE_BODY, '…');
        }

        return self::send($to, ['type' => 'image', 'image' => $image], 'sendImage', $messageId);
    }

    /**
     * Envío común por el número central. Registra estado y WAMID del mensaje
     * local; los logs llevan solo metadatos.
     */
    private static function send(string $to, array $message, string $operation, ?int $messageId = null, array $logContext = []): bool
    {
        self::$lastSendFailure = null;

        if (!self::ensureCredentials($operation)) {
            self::$lastSendFailure = ['kind' => self::FAILURE_PERMANENT, 'detail' => 'Número central de WhatsApp sin configurar.'];

            if ($messageId !== null) {
                WhatsAppStatusTracker::setStatusForMessage($messageId, 'failed');
            }

            return false;
        }

        try {
            if ($messageId !== null) {
                WhatsAppStatusTracker::markPending($messageId);
            }

            // Remitente: siempre el phone_number_id activo. Un respaldo solo
            // cambia el token, nunca el número (ver withCredentialFallback).
            [$response] = self::withCredentialFallback($operation, fn (WhatsAppCredentials $credentials) => Http::withToken($credentials->accessToken)
                ->timeout(15)
                ->post(self::graphUrl($credentials->phoneNumberId . '/messages'), [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $to,
                    ...$message,
                ]), ['message_id' => $messageId]);

            if (!$response->successful()) {
                if ($messageId !== null) {
                    WhatsAppStatusTracker::setStatusForMessage($messageId, 'failed');
                }

                self::$lastSendFailure = self::classifyFailure($response);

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

            self::$lastSendFailure = ['kind' => self::FAILURE_UNCERTAIN, 'detail' => 'Sin respuesta de Meta (' . class_basename($e) . ').'];

            Log::error('WhatsApp send error', [
                'operation' => $operation,
                'message_id' => $messageId,
                ...LogContext::exception($e),
            ]);

            return false;
        }
    }

    /** Resultados de sendRawBody(). */
    public const OUTCOME_ACCEPTED = 'accepted';
    public const OUTCOME_REJECTED = 'rejected';
    public const OUTCOME_UNKNOWN = 'unknown';

    /**
     * Envía un cuerpo HTTP YA SERIALIZADO, byte a byte (Http::withBody, sin
     * volver a codificar), al endpoint del phone_number_id indicado. Lo usa
     * el informe de órdenes, cuyo cuerpo es una instantánea validada por hash.
     *
     * El respaldo de credenciales (withCredentialFallback) solo cambia el
     * token: el cuerpo, el destinatario y el endpoint son los mismos.
     *
     * Resultado:
     * - accepted: 2xx con WAMID (se guarda en el mensaje local de inmediato);
     * - rejected: Meta respondió sin aceptarlo, o no se llegó a conectar
     *   (DNS / conexión rechazada): el mensaje NO salió;
     * - unknown: timeout, conexión cortada, 5xx sin error de Meta, 2xx sin
     *   WAMID o excepción tras iniciar la petición: Meta pudo aceptarlo.
     *
     * @return array{outcome: string, wamid: ?string, detail: ?string}
     */
    public static function sendRawBody(string $phoneNumberId, string $body, ?int $messageId = null): array
    {
        self::$lastSendFailure = null;

        if (!self::ensureCredentials('sendReport')) {
            return ['outcome' => self::OUTCOME_REJECTED, 'wamid' => null, 'detail' => 'Número central de WhatsApp sin configurar.'];
        }

        try {
            [$response] = self::withCredentialFallback('sendReport', fn (WhatsAppCredentials $credentials) => Http::withToken($credentials->accessToken)
                ->timeout(15)
                ->withBody($body, 'application/json')
                ->post(self::graphUrl($phoneNumberId . '/messages')), ['message_id' => $messageId]);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            // cURL 6 (DNS) y 7 (conexión rechazada): la petición nunca salió.
            $neverSent = (bool) preg_match('/cURL error (6|7):/', $e->getMessage());
            Log::error('WhatsApp report send connection error', ['message_id' => $messageId, 'never_sent' => $neverSent, ...LogContext::exception($e)]);

            return ['outcome' => $neverSent ? self::OUTCOME_REJECTED : self::OUTCOME_UNKNOWN, 'wamid' => null, 'detail' => 'Sin respuesta de Meta (' . class_basename($e) . ').'];
        } catch (\Throwable $e) {
            Log::error('WhatsApp report send error', ['message_id' => $messageId, ...LogContext::exception($e)]);

            return ['outcome' => self::OUTCOME_UNKNOWN, 'wamid' => null, 'detail' => 'Error al enviar (' . class_basename($e) . ').'];
        }

        if ($response->successful()) {
            $wamid = data_get($response->json(), 'messages.0.id');

            if (!$wamid) {
                return ['outcome' => self::OUTCOME_UNKNOWN, 'wamid' => null, 'detail' => 'Meta respondió sin identificador de mensaje.'];
            }

            // De inmediato: si el proceso cae después, el WAMID permite conciliar.
            if ($messageId !== null) {
                WhatsAppStatusTracker::trackWamid($messageId, $wamid);
                \App\Models\WhatsAppMessage::whereKey($messageId)->update(['wamid' => $wamid]);
            }

            return ['outcome' => self::OUTCOME_ACCEPTED, 'wamid' => $wamid, 'detail' => null];
        }

        $failure = self::classifyFailure($response);
        self::$lastSendFailure = $failure;
        Log::warning('WhatsApp report send failed', ['message_id' => $messageId, 'status' => $response->status(), 'meta_error' => LogContext::metaApiError($response->json())]);

        return [
            'outcome' => $failure['kind'] === self::FAILURE_UNCERTAIN ? self::OUTCOME_UNKNOWN : self::OUTCOME_REJECTED,
            'wamid' => null,
            'detail' => mb_strimwidth((string) ($response->json('error.message') ?? $failure['detail']), 0, 250),
        ];
    }

    /**
     * Fallo del último envío de ESTE proceso (null si tuvo éxito). Solo
     * metadatos (HTTP y código de Meta), nunca destinatario ni contenido.
     *
     * @return array{kind: string, detail: string}|null
     */
    public static function lastSendFailure(): ?array
    {
        return self::$lastSendFailure;
    }

    /** @return array{kind: string, detail: string} */
    private static function classifyFailure(\Illuminate\Http\Client\Response $response): array
    {
        $status = $response->status();
        $error = $response->json('error');
        $code = is_array($error) ? (int) ($error['code'] ?? 0) : 0;
        $detail = "HTTP {$status}" . ($code ? ", código Meta {$code}" : '') . '.';

        $kind = match (true) {
            $status === 429, in_array($code, self::THROTTLING_CODES, true) => self::FAILURE_RETRYABLE,
            is_array($error) && ($error['is_transient'] ?? false) === true => self::FAILURE_RETRYABLE,
            $status >= 500 => is_array($error) ? self::FAILURE_RETRYABLE : self::FAILURE_UNCERTAIN,
            default => self::FAILURE_PERMANENT,
        };

        return ['kind' => $kind, 'detail' => $detail];
    }

    /**
     * Ejecuta una llamada a la Graph API con las credenciales activas y, solo
     * en un caso muy acotado, la repite UNA vez con las del .env:
     *
     * - las activas vienen del panel (Filament), y
     * - Meta respondió un rechazo DEFINITIVO de credencial: HTTP 401/403 o
     *   error.code 190 (token inválido o expirado). Ese rechazo ocurre antes
     *   de procesar el mensaje, así que repetir no puede duplicarlo, y
     * - WHATSAPP_* del .env está completo, con EXACTAMENTE el mismo
     *   phone_number_id (el remitente no cambia) y un token distinto.
     *
     * Nunca hay respaldo ante timeout, error de red (excepción: se propaga),
     * 429 o 5xx: el resultado es ambiguo y repetir podría duplicar mensajes.
     * Cada operación empieza de nuevo por el panel. Los logs llevan la causa y
     * la fuente, nunca tokens.
     *
     * @param \Closure(WhatsAppCredentials): \Illuminate\Http\Client\Response $request
     * @return array{0: \Illuminate\Http\Client\Response, 1: WhatsAppCredentials} respuesta final y credenciales que la produjeron
     */
    private static function withCredentialFallback(string $operation, \Closure $request, array $logContext = []): array
    {
        $credentials = PlatformSettings::whatsapp();
        $response = $request($credentials);

        if ($credentials->source !== PlatformSettings::SOURCE_PANEL || !self::isDefinitiveAuthError($response)) {
            return [$response, $credentials];
        }

        $env = PlatformSettings::envWhatsApp();
        $context = [
            'operation' => $operation,
            'status' => $response->status(),
            'meta_code' => $response->json('error.code'),
            'from' => 'panel',
            'to' => 'env',
            ...$logContext,
        ];

        $blocked = match (true) {
            !$env->isComplete() => 'env_incomplete',
            $env->phoneNumberId !== $credentials->phoneNumberId => 'phone_number_id_mismatch',
            hash_equals($env->accessToken, $credentials->accessToken) => 'same_token',
            default => null,
        };

        if ($blocked !== null) {
            Log::warning('WHATSAPP_CREDENTIAL_FALLBACK_BLOCKED', [...$context, 'reason' => $blocked]);

            return [$response, $credentials];
        }

        Log::warning('WHATSAPP_CREDENTIAL_FALLBACK', $context);

        return [$request($env), $env];
    }

    /** Rechazo definitivo de credencial por parte de Meta. */
    private static function isDefinitiveAuthError(\Illuminate\Http\Client\Response $response): bool
    {
        return in_array($response->status(), [401, 403], true)
            || (!$response->successful() && (int) $response->json('error.code') === 190 && $response->status() < 500);
    }

    /**
     * Prueba credenciales contra la Graph API (GET del phone_number_id) y,
     * si hay número visible, que coincida con el registrado en Meta. Solo
     * consulta: no persiste nada. El mensaje nunca incluye el token.
     */
    public static function checkCredentials(WhatsAppCredentials $credentials): CheckResult
    {
        if (!$credentials->isComplete()) {
            return new CheckResult(CheckResult::CONFIG, 'Faltan Phone Number ID o Access Token (ni en el panel ni en el .env).');
        }

        try {
            $response = Http::withToken($credentials->accessToken)
                ->timeout(10)
                ->get(self::graphUrl(rawurlencode($credentials->phoneNumberId)));
        } catch (\Exception $e) {
            return new CheckResult(CheckResult::UNAVAILABLE, 'Meta no respondió (' . class_basename($e) . '). Inténtalo más tarde.');
        }

        if ($response->successful()) {
            $metaDisplay = Phone::normalize((string) $response->json('display_phone_number'));
            $expected = Phone::normalize($credentials->displayPhone);

            if ($expected !== '' && $metaDisplay !== '' && $metaDisplay !== $expected) {
                return new CheckResult(CheckResult::CONFIG, "El número de visualización ({$expected}) no coincide con el registrado en Meta para ese Phone Number ID ({$metaDisplay}).");
            }

            return new CheckResult(CheckResult::OK, 'Conexión correcta. Número en Meta: ' . ($metaDisplay ?: 'desconocido') . '.');
        }

        $error = PlatformSettings::redact(mb_substr((string) ($response->json('error.message') ?? 'sin detalle'), 0, 200), $credentials->accessToken);
        $kind = match ((int) $response->json('error.code')) {
            190, 10, 200 => CheckResult::AUTH,               // token inválido/expirado o sin permiso
            4, 17, 32, 613, 80007 => CheckResult::UNAVAILABLE, // límites de tasa
            100, 803 => CheckResult::CONFIG,                 // ID inexistente o inaccesible
            default => CheckResult::kindForHttpStatus($response->status()),
        };

        return new CheckResult($kind, 'Meta: ' . CheckResult::kindLabel($kind) . " (HTTP {$response->status()}: {$error}).");
    }

    /**
     * Descarga un archivo de WhatsApp al disco local (privado).
     *
     * @return string|null Ruta relativa en el disco local, o null si falló
     */
    public static function downloadMedia(string $mediaId, ?string $mimeType = null, string $directory = 'whatsapp_media'): ?string
    {
        // El id forma el nombre del archivo: nunca separadores ni "..".
        if (!preg_match(self::MEDIA_ID_PATTERN, $mediaId)) {
            Log::warning('WhatsApp media id inválido, descarga omitida');

            return null;
        }

        if (!self::ensureCredentials('downloadMedia')) {
            return null;
        }

        try {
            [$urlResponse, $credentials] = self::withCredentialFallback(
                'downloadMedia',
                fn (WhatsAppCredentials $credentials) => Http::withToken($credentials->accessToken)->timeout(30)->get(self::graphUrl($mediaId)),
            );
            $token = $credentials->accessToken;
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
