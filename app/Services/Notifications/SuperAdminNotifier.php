<?php

namespace App\Services\Notifications;

use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Avisos por WhatsApp (texto libre, número central) a los superadmins con
 * users.whatsapp configurado. Fuera de la ventana de 24 h de cada superadmin
 * Meta no entrega el texto libre: el panel sigue siendo el canal fiable.
 */
class SuperAdminNotifier
{
    /**
     * Envía $text a cada superadmin con WhatsApp. Devuelve los destinatarios
     * (vacío si no hay ninguno). No interrumpe el flujo si un envío falla.
     *
     * @return Collection<int, User>
     */
    public function notify(string $text): Collection
    {
        $superAdmins = User::where('is_super_admin', true)
            ->whereNotNull('whatsapp')
            ->get();

        foreach ($superAdmins as $admin) {
            WhatsAppService::sendMessage($admin->whatsapp, $text);
        }

        return $superAdmins;
    }

    /**
     * Meta reportó que un mensaje saliente NO se pudo entregar. El llamador
     * garantiza que se invoque solo la primera vez que ese wamid falla.
     */
    public function deliveryFailure(WhatsAppMessage $message, array $errors): void
    {
        $reason = $errors[0]['title'] ?? $errors[0]['message'] ?? 'Motivo desconocido';
        $preview = mb_strimwidth($message->content ?? '', 0, 100, '…');

        $alertText = "⚠️ *Mensaje de WhatsApp NO entregado*\n"
            . 'Contexto: ' . ($message->context_key ?? 'sin contexto') . "\n"
            . "Para: {$message->customer_phone}\n"
            . "Contenido: \"{$preview}\"\n"
            . "Motivo (Meta): {$reason}";

        $superAdmins = $this->notify($alertText);

        if ($superAdmins->isEmpty()) {
            return;
        }

        Log::info('DELIVERY_ALERT: Superadmins notificados de mensaje fallido', [
            'message_id' => $message->id,
            'context' => $message->context_key,
            'reason' => $reason,
            'alerted_admins' => $superAdmins->pluck('id')->all(),
        ]);
    }
}
