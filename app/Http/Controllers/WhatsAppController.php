<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\StoreManager;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSession;
use App\Services\Admin\AdminActionException;
use App\Services\Admin\StoreAdminService;
use App\Services\Notifications\SuperAdminNotifier;
use App\Services\WhatsAppService;
use App\Services\WhatsAppStatusTracker;
use App\Services\Workshop\WorkshopContactHandler;
use App\Support\LogContext;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class WhatsAppController extends Controller
{
    /**
     * Handle Meta WhatsApp webhook verification challenge.
     * GET /api/whatsapp/webhook
     *
     * El verify token es GLOBAL (uno por Meta App), no por store.
     * PHP convierte hub.mode → hub_mode en el query string.
     */
    public function verify(Request $request)
    {
        $expectedToken = (string) config('services.whatsapp.verify_token');

        $mode = $request->input('hub_mode');
        $challenge = $request->input('hub_challenge');
        $verifyToken = (string) $request->input('hub_verify_token');

        if ($mode === 'subscribe' && $expectedToken !== '' && hash_equals($expectedToken, $verifyToken)) {
            // IMPORTANTE: Retornar solo el challenge como texto plano
            return response($challenge, 200)
                    ->header('Content-Type', 'text/plain');
        }

        Log::warning('WhatsApp webhook verification failed', ['mode' => $mode]);
        return response('Forbidden', 403);
    }


    /**
     * Handle incoming WhatsApp events from Meta webhook.
     * POST /api/whatsapp/webhook  (firma validada por VerifyMetaSignature)
     *
     * Número CENTRAL: el webhook resuelve la plataforma, no un taller. Solo
     * se procesan los `change` cuyo value.metadata.phone_number_id es el
     * número central configurado; el contexto (taller, propietario o sin
     * registro) lo resuelve el job por teléfono. Un mismo POST puede traer
     * varios entries/changes/messages.
     *
     * Siempre responde 200 a Meta para que no reintente indefinidamente.
     */
    public function handle(Request $request): Response
    {
        $payload = $request->json()->all();
        $platformPhoneId = \App\Services\Platform\PlatformSettings::whatsapp()->phoneNumberId;

        foreach (($payload['entry'] ?? []) as $entry) {
            foreach (($entry['changes'] ?? []) as $change) {
                $value = $change['value'] ?? [];
                $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');

                if ($platformPhoneId === '' || $phoneNumberId !== $platformPhoneId) {
                    Log::info('WhatsApp webhook: phone_number_id distinto del número central, evento ignorado', [
                        'phone_number_id' => $phoneNumberId ?: null,
                        'platform_configured' => $platformPhoneId !== '',
                    ]);
                    continue;
                }

                if (!empty($value['statuses'])) {
                    $this->processStatuses($value['statuses']);
                }

                foreach (($value['messages'] ?? []) as $message) {
                    try {
                        $this->processMessage($message);
                    } catch (\Throwable $e) {
                        // Un mensaje defectuoso no debe tumbar el resto del lote
                        // ni provocar reintentos de Meta (el WAMID ya quedó
                        // marcado como procesado).
                        Log::error('WhatsApp webhook: error procesando mensaje', [
                            'message_id' => $message['id'] ?? null,
                            ...LogContext::exception($e),
                        ]);
                    }
                }
            }
        }

        return response('EVENT_RECEIVED', 200);
    }

    /** Actualiza el estado de entrega de los mensajes salientes del número central. */
    private function processStatuses(array $statuses): void
    {
        foreach ($statuses as $statusEvent) {
            $wamid = $statusEvent['id'] ?? null;
            $status = $statusEvent['status'] ?? null;

            if (!$wamid || !$status) {
                continue;
            }

            WhatsAppStatusTracker::setStatusForWamid($wamid, $status);
            // Informes de órdenes de trabajo: el resultado queda en su intento
            // de envío. Correlación por WAMID y, si falta, por el dato firmado
            // biz_opaque_callback_data (puede fijar el WAMID del mensaje local).
            \App\Services\Workshop\WorkOrderReportService::applyDeliveryStatus(
                $wamid,
                $status,
                $statusEvent['errors'] ?? null,
                isset($statusEvent['biz_opaque_callback_data']) ? (string) $statusEvent['biz_opaque_callback_data'] : null,
                isset($statusEvent['recipient_id']) ? (string) $statusEvent['recipient_id'] : null,
            );

            $trackedMessage = WhatsAppMessage::where('wamid', $wamid)->first();

            // Sin retrocesos: un estado atrasado o duplicado no cambia nada
            // (ver App\Support\DeliveryStatus). Tener WAMID = Meta lo aceptó.
            $next = $trackedMessage ? \App\Support\DeliveryStatus::next($trackedMessage->delivery_status, $status, true) : null;

            if ($status === 'failed' && !empty($statusEvent['errors'])) {
                Log::warning('WhatsApp status event: message FAILED', [
                    'wamid' => $wamid,
                    'status' => $status,
                    'errors' => LogContext::metaErrors($statusEvent['errors']),
                ]);

                if ($next === 'failed') {
                    $trackedMessage->update([
                        'delivery_status' => 'failed',
                        'delivery_error' => json_encode($statusEvent['errors']),
                    ]);

                    app(SuperAdminNotifier::class)->deliveryFailure($trackedMessage, $statusEvent['errors']);
                }
            } else {
                Log::info('WhatsApp status event processed', [
                    'wamid' => $wamid,
                    'status' => $status,
                ]);

                if ($next !== null) {
                    $trackedMessage->update(['delivery_status' => $next]);
                }
            }
        }
    }

    /** Procesa un mensaje entrante al número central. */
    private function processMessage(array $message): void
    {
        $phoneId = $message['id'] ?? null; // WAMID único de Meta

        // Idempotencia: Cache::add() es atómico; un reintento de Meta (o dos
        // entregas casi simultáneas del mismo WAMID) no dispara el job dos veces.
        if ($phoneId && !Cache::add("whatsapp_msg_processed:{$phoneId}", true, now()->addMinutes(10))) {
            Log::warning('WhatsApp Webhook: Reintento de Meta detectado e ignorado.', ['message_id' => $phoneId]);
            return;
        }

        $type = $message['type'] ?? null;
        $fromPhone = Phone::normalize($message['from'] ?? null);

        // Solo metadatos: nunca el payload, el texto, el remitente ni el referral.
        Log::info('INCOMING_MESSAGE: Mensaje recibido', [
            'message_id'   => $phoneId,
            'type'         => $type,
            'text_length'  => mb_strlen((string) ($message['text']['body'] ?? '')),
            'has_referral' => isset($message['referral']),
        ]);

        if ($fromPhone === '') {
            return;
        }

        // Cualquier mensaje entrante abre la ventana de 24 h del teléfono con
        // el número central (texto libre permitido). Índice único: webhooks
        // simultáneos no duplican la sesión.
        WhatsAppSession::touchInbound($fromPhone);

        // SUPERADMIN: comando STORE (estado, nombre y encargado de un taller).
        if ($type === 'text') {
            $textBody = $message['text']['body'] ?? null;

            if ($textBody && ($storeUpdate = $this->parseStoreCommand($textBody))
                && ($superAdmin = User::where('whatsapp', $fromPhone)->where('is_super_admin', true)->first())) {
                $this->handleStoreCommand($fromPhone, $storeUpdate, $superAdmin);
                return;
            }
        }

        // Tipos procesados por el job: text, audio/voice, contactos
        // compartidos, respuestas interactivas (botones/listas), botones de
        // plantilla e imagen /
        // documento (comprobante de pago de un taller en registro o foto de
        // una orden de trabajo del personal de un taller; lo decide el job). Ubicación y otros tipos aún no tienen flujo: se
        // registran y no se procesan.
        $body = null;
        $mediaId = null;
        $replyId = null;
        $mimeType = null;
        $contacts = [];

        switch ($type) {
            case 'text':
                $body = $message['text']['body'] ?? null;
                break;

            case 'audio':
            case 'voice':
                // Body vacío: el job transcribe.
                $mediaId = $message[$type]['id'] ?? null;
                break;

            case 'image':
            case 'document':
                // El pie de foto se conserva: en las fotos de órdenes indica la
                // placa (lo lee el backend, no la IA). Los comprobantes no lo usan.
                $mediaId = $message[$type]['id'] ?? null;
                $mimeType = $message[$type]['mime_type'] ?? null;
                $body = isset($message[$type]['caption']) ? mb_substr((string) $message[$type]['caption'], 0, 1024) : null;
                break;

            case 'interactive':
                $reply = $message['interactive']['button_reply'] ?? $message['interactive']['list_reply'] ?? null;
                $replyId = isset($reply['id']) ? (string) $reply['id'] : null;
                $body = $reply['title'] ?? null;
                break;

            case 'button':
                // Botón de respuesta rápida de una plantilla.
                $replyId = isset($message['button']['payload']) ? (string) $message['button']['payload'] : null;
                $body = $message['button']['text'] ?? null;
                break;

            case 'contacts':
                // Contacto(s) compartido(s): solo nombre y teléfonos; el job
                // los ofrece como teléfono del cliente (WorkshopContactHandler).
                $contacts = WorkshopContactHandler::sanitize($message['contacts'] ?? []);
                break;

            case 'location':
                Log::info('LOCATION_RECEIVED: ubicación recibida (sin flujo asociado)', [
                    'message_id'      => $phoneId,
                    'has_coordinates' => isset($message['location']['latitude'], $message['location']['longitude']),
                    'has_address'     => filled($message['location']['address'] ?? null),
                ]);
                return;

            default:
                Log::info('UNSUPPORTED_MESSAGE_TYPE: mensaje no procesado', ['message_id' => $phoneId, 'type' => $type]);
                return;
        }

        if (blank($body) && !$mediaId && !$replyId && $contacts === []) {
            return;
        }

        ProcessWhatsAppMessage::dispatch($fromPhone, $body, $phoneId, $type, $mediaId, $replyId, $mimeType, $contacts);

        Log::info('WhatsApp message queued for processing', ['message_id' => $phoneId, 'type' => $type]);
    }

    /**
     * Parsea un comando STORE del superadmin.
     * Formatos soportados:
     *   STORE 2 WHATSAPP 573001234567
     *   STORE 2 NOMBRE Taller X
     *   STORE 2 DEMO <motivo> | STORE 2 ACTIVE | STORE 2 INACTIVE [motivo]
     *   STORE 2 WHATSAPP 573001234567 NOMBRE Taller X
     */
    private function parseStoreCommand(string $text): ?array
    {
        if (!preg_match('/^STORE\s+(\d+)\s+(.+)$/i', trim($text), $matches)) {
            return null;
        }

        $storeId = (int) $matches[1];
        $rest    = trim($matches[2]);
        $updates = [];

        if (preg_match('/^(DEMO|ACTIVE|INACTIVE)(?:\s+(.+))?$/is', $rest, $sm)) {
            $updates['status'] = strtolower($sm[1]);
            $updates['status_reason'] = isset($sm[2]) ? trim($sm[2]) : null;
        }

        if (preg_match('/WHATSAPP\s+(\d{10,15})/i', $rest, $wm)) {
            $updates['store_whatsapp'] = $wm[1];
        }

        if (preg_match('/NOMBRE\s+(.+?)(?:\s+WHATSAPP|\s+DEMO|\s+ACTIVE|$)/i', $rest, $nm)) {
            $updates['name'] = trim($nm[1]);
        }

        return empty($updates) ? null : ['store_id' => $storeId, 'updates' => $updates];
    }

    /**
     * Ejecuta el comando STORE: actualiza el taller indicado y responde por el
     * número central. Los cambios de estado pasan por StoreAdminService (mismas
     * reglas y auditoría que el panel, origen whatsapp_command).
     */
    private function handleStoreCommand(string $fromPhone, array $command, User $superAdmin): void
    {
        $targetStore = Store::find($command['store_id']);

        if (!$targetStore) {
            WhatsAppService::sendMessage($fromPhone, "❌ Store #{$command['store_id']} no encontrado.");
            return;
        }

        $status = $command['updates']['status'] ?? null;
        $statusReason = $command['updates']['status_reason'] ?? null;
        unset($command['updates']['status'], $command['updates']['status_reason']);

        if ($status !== null) {
            try {
                $this->applyStoreStatusCommand($targetStore, $status, $statusReason, $superAdmin);
            } catch (AdminActionException $e) {
                WhatsAppService::sendMessage($fromPhone, "❌ Store #{$targetStore->id}: {$e->getMessage()}");
                return;
            }
        }

        // WHATSAPP define un encargado (store_managers), no una columna del store.
        $managerPhone = $command['updates']['store_whatsapp'] ?? null;
        unset($command['updates']['store_whatsapp']);

        if ($managerPhone) {
            try {
                // Registra o reactiva; no pisa el nombre ya configurado.
                $storeManager = StoreManager::firstOrNew([
                    'store_id' => $targetStore->id,
                    'phone' => Phone::normalize($managerPhone),
                ]);
                $storeManager->is_active = true;
                $storeManager->name ??= 'Encargado';
                $storeManager->save();
            } catch (\InvalidArgumentException $e) {
                WhatsAppService::sendMessage($fromPhone, "❌ {$e->getMessage()}");
                return;
            }
        }

        if ($command['updates'] !== []) {
            $targetStore->update($command['updates']);
        }

        Log::info('STORE_COMMAND: Store actualizado por superadmin', [
            'store_id' => $targetStore->id,
            'fields'   => array_keys(array_filter([...$command['updates'], 'status' => $status, 'manager' => $managerPhone])),
        ]);

        $statusLabels = ['active' => '✅ Activo', 'demo' => '🎯 Demo', 'inactive' => '⏸️ Inactivo'];
        $lines = ["✅ *Store #{$targetStore->id} actualizado:*"];
        if ($status !== null) {
            $lines[] = '🔄 Status: ' . ($statusLabels[$status] ?? $status);
        }
        if (isset($command['updates']['name'])) {
            $lines[] = "🏪 Nombre: {$command['updates']['name']}";
        }
        if ($managerPhone) {
            $lines[] = "📱 Encargado: {$managerPhone}";
        }

        WhatsAppService::sendMessage($fromPhone, implode("\n", $lines));
    }

    /** ACTIVE → habilitar; INACTIVE → desactivar; DEMO → conceder demo (exige motivo). */
    private function applyStoreStatusCommand(Store $store, string $status, ?string $reason, User $superAdmin): void
    {
        $service = app(StoreAdminService::class);
        $source = StoreAuditEvent::SOURCE_WHATSAPP_COMMAND;

        match ($status) {
            'active' => $service->enable($store, $superAdmin, $reason ?: 'Comando STORE por WhatsApp', $source),
            'inactive' => $service->deactivate($store, $superAdmin, $reason ?: 'Comando STORE por WhatsApp', $source),
            'demo' => $service->grantDemo($store, $superAdmin, $reason, $source), // sin motivo, el servicio lo rechaza
        };
    }
}
