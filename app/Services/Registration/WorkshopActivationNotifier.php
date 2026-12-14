<?php

namespace App\Services\Registration;

use App\Models\RegistrantNotification;
use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\WhatsAppTemplate;
use App\Services\Billing\SubscriptionService;
use App\Services\Conversations\ConversationContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Aviso al responsable (registro por WhatsApp) de que su taller quedó
 * EFECTIVAMENTE activo: pasó de no poder operar a poder operar
 * (Store::canOperateWorkshop) por habilitarlo, conceder demo o activar una
 * suscripción. Aprobar el registro no basta y no dispara este aviso.
 *
 * - Se llama después del commit de la operación (DB::afterCommit): si la
 *   transacción se revierte, no se avisa.
 * - Un aviso por activación: el evento de auditoría que activó el taller
 *   (disparador) es la clave del aviso (registrant_notifications.dedupe_key);
 *   una segunda llamada para el mismo disparador (acción anidada, reintento,
 *   doble clic) no crea otro.
 * - La entrega, los reintentos ante fallos temporales de Meta y el registro
 *   de estado, intentos y último error los hace RegistrantNotificationService
 *   (en cola). Nunca lanza ni revierte la activación.
 * - Canal: texto libre en la ventana de 24 h; si no, plantilla aprobada
 *   workshop_activated (utility). Ver RegistrantNotifier.
 */
class WorkshopActivationNotifier
{
    public const NOT_ACTIVATED = 'not_activated';
    public const ALREADY_NOTIFIED = 'already_notified';
    public const QUEUED = 'queued';

    /** Campos disponibles para el parameters_map de la plantilla. */
    public const FIELDS = ['person_name', 'store_name', 'city', 'valid_until'];

    /** Texto sugerido para crear la plantilla Utility en Meta (trámite manual). */
    public const SUGGESTED_BODY = 'Hola {{1}}, tu taller {{2}} ya está activo y puede empezar a registrar órdenes de trabajo por este número de WhatsApp. Vigencia: {{3}}.';

    /** Acciones de auditoría que pueden dejar operable un taller. */
    private const TRIGGERS = [
        StoreAuditEvent::STORE_STATUS_CHANGED,
        StoreAuditEvent::STORE_DEMO_GRANTED,
        StoreAuditEvent::SUBSCRIPTION_ACTIVATED,
    ];

    public function __construct(
        private readonly RegistrantNotifier $registrant,
        private readonly RegistrantNotificationService $notifications,
    ) {}

    /** Si el taller puede operar AHORA (lectura actual, también dentro de una transacción en curso). */
    public static function operable(Store $store): bool
    {
        return (bool) Store::find($store->getKey())?->canOperateWorkshop();
    }

    /**
     * Programa el aviso para después del commit de la transacción en curso
     * (inmediato si no hay ninguna; descartado si se revierte). Nunca
     * condiciona ni revierte la operación que lo programa.
     */
    public static function afterCommit(bool $wasOperable, Store $store): Store
    {
        DB::afterCommit(fn () => app(self::class)->notifyIfActivated($store, $wasOperable));

        return $store;
    }

    /** @param  bool  $wasOperable  si el taller ya podía operar ANTES de la operación */
    public function notifyIfActivated(Store $store, bool $wasOperable): string
    {
        try {
            return $this->run($store, $wasOperable);
        } catch (\Throwable $e) {
            Log::warning('WORKSHOP_ACTIVATION_NOT_DELIVERED', ['store_id' => $store->id, 'error' => $e::class]);

            return RegistrantNotifier::SEND_FAILED;
        }
    }

    private function run(Store $store, bool $wasOperable): string
    {
        $store = Store::find($store->id);

        if ($wasOperable || $store === null || ! $store->canOperateWorkshop()) {
            return self::NOT_ACTIVATED;
        }

        $contact = $this->registrant->recipient($store);

        if ($contact === null) {
            return RegistrantNotifier::NOT_WHATSAPP_REGISTRATION;
        }

        $trigger = StoreAuditEvent::where('store_id', $store->id)->whereIn('action', self::TRIGGERS)->latest('id')->first();

        if ($trigger === null) {
            return self::NOT_ACTIVATED;
        }

        $notification = $this->notifications->queue($store, RegistrantNotification::KIND_WORKSHOP_ACTIVATED, "workshop_activated:{$trigger->id}", [
            'trigger_event_id' => $trigger->id,
            'person_name' => (string) $contact->name,
            'store_name' => (string) $store->name,
            'city' => (string) $store->city,
            'valid_until' => $this->validUntil($store),
        ]);

        if ($notification === null) {
            return self::ALREADY_NOTIFIED;
        }

        // Con cola síncrona el primer intento ya ocurrió; en cola real queda pendiente.
        return $notification->outcome ?? self::QUEUED;
    }

    public static function freeText(Store $store, string $validUntil): string
    {
        return "✅ ¡Tu taller «{$store->name}» ya está activo!\n"
            . "Ya puedes registrar órdenes de trabajo por este número: envíame la placa del vehículo y los trabajos realizados, por texto o nota de voz.\n"
            . "Vigencia: {$validUntil}.";
    }

    /** Vigencia que respalda la operación: fin de la suscripción vigente o, sin ella, modo demo. */
    private function validUntil(Store $store): string
    {
        $subscription = $store->subscriptions()->current()->orderByDesc('ends_at')->first();

        if ($subscription !== null) {
            return 'hasta el ' . $subscription->ends_at->copy()->setTimezone(SubscriptionService::billingTimezone())->format('d/m/Y H:i') . ' (hora Bogotá)';
        }

        return 'modo demostración';
    }
}
