<?php

namespace App\Services\Workshop;

use App\Models\StoreManager;
use App\Models\Vehicle;
use App\Models\WhatsAppMessage;
use App\Models\WorkOrder;
use App\Models\WorkOrderPhoto;
use App\Services\Conversations\ContextMenu;
use App\Services\Conversations\ContextResolver;
use App\Services\Conversations\ConversationContext;
use App\Services\Conversations\InboundMessage;
use App\Services\Identity\IdentityService;
use App\Services\WhatsAppService;
use App\Support\Phone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Botones de fotografías de órdenes (sin IA) y mensajes del sistema:
 *   wop:c:{token}:{r|p}       ¿comprobante de pago (r) o foto de vehículo (p)?
 *   wop:a:{foto}:{orden}:{b|s} asociar a ESA orden (b: el envío hasta la foto; s: solo la foto)
 *   wop:v:{foto}:{vehículo}:{b|s} la foto es de ESE vehículo (con órdenes abiertas)
 *   wop:x:{foto}:{b|s}        «Es otro vehículo»: lista de vehículos con órdenes abiertas
 *   wop:k:{foto}              dejar pendiente (no cambia nada)
 *   wop:p:{foto}              ver una foto pendiente (se reenvía) y asociarla
 *   wop:o:{orden}             ver las fotos de ESA orden
 *   wop:r:{foto}:{orden}      retirar la foto de la orden (solo abierta)
 *
 * Al pulsar, el backend vuelve a autorizar a quien pulsa como gestor ACTIVO
 * del taller de la foto (u orden) —cualquier gestor del taller, no solo
 * quien la envió— y WorkOrderPhotoService vuelve a validar orden, estado,
 * placa y foto con bloqueo. La IA nunca asocia ni elige órdenes.
 */
class WorkOrderPhotoHandler
{
    public const PREFIX = 'wop:';

    /** Órdenes / vehículos por lista (deja filas para «otro vehículo» y «dejar pendiente»). */
    private const MAX_CHOICES = 8;

    /** Fotos de una orden reenviadas por solicitud. */
    public const MAX_SHOWN = 10;

    private const PATTERNS = [
        'c' => '/^wop:c:([a-z0-9]{16}):(r|p)$/',
        'a' => '/^wop:a:(\d+):(\d+):(b|s)$/',
        'v' => '/^wop:v:(\d+):(\d+):(b|s)$/',
        'x' => '/^wop:x:(\d+):(b|s)$/',
        'k' => '/^wop:k:(\d+)$/',
        'p' => '/^wop:p:(\d+)$/',
        'o' => '/^wop:o:(\d+)$/',
        'r' => '/^wop:r:(\d+):(\d+)$/',
    ];

    public function __construct(
        private readonly IdentityService $identity,
        private readonly WorkOrderPhotoService $photos,
        private readonly WorkshopQueryService $queries,
    ) {}

    public static function handles(?string $replyId): bool
    {
        return $replyId !== null && str_starts_with($replyId, self::PREFIX);
    }

    public function handle(string $from, string $replyId, ?string $wamid): void
    {
        $action = substr($replyId, strlen(self::PREFIX), 1);
        $m = isset(self::PATTERNS[$action]) && preg_match(self::PATTERNS[$action], $replyId, $match) ? $match : null;

        if (!$m) {
            $this->reject($from, $wamid, 'malformed');

            return;
        }

        if ($action === 'c') {
            $this->handleKind($from, $m[1], $m[2], $wamid);

            return;
        }

        if ($action === 'o') {
            $order = WorkOrder::withoutGlobalScope('store')->find((int) $m[1]);
            [$context, $manager] = $order ? $this->authorize($from, $order->store_id) : [null, null];

            if (!$manager) {
                $this->reject($from, $wamid, 'not_authorized');

                return;
            }

            $this->save($context, $from, 'user', "[Botón] Fotos de la orden #{$order->id}");
            $this->sendOrderPhotos($manager, $order, $from);

            return;
        }

        $photo = WorkOrderPhoto::withoutGlobalScope('store')->find((int) $m[1]);
        [$context, $manager] = $photo ? $this->authorize($from, $photo->store_id) : [null, null];

        if (!$manager) {
            $this->reject($from, $wamid, 'not_authorized');

            return;
        }

        $this->save($context, $from, 'user', '[Botón] ' . match ($action) {
            'a' => "Asociar foto #{$photo->id} a la orden #{$m[2]}",
            'v' => "Foto #{$photo->id}: vehículo elegido",
            'x' => 'Es otro vehículo',
            'k' => 'Dejar pendiente',
            'p' => "Ver foto #{$photo->id}",
            default => "Retirar foto #{$photo->id}",
        });

        match ($action) {
            'a' => $this->attach($context, $manager, $photo, (int) $m[2], $m[3], $from, $wamid),
            'v' => $this->choosePlate($context, $manager, $photo, (int) $m[2], $m[3], $from),
            'x' => $this->sendVehicleChoice($photo, $from, $m[2], 'other'),
            'k' => $this->keep($context, $photo, $from),
            'p' => $this->showPending($context, $manager, $photo, $from),
            default => $this->detach($context, $manager, $photo, (int) $m[2], $from, $wamid),
        };
    }

    /**
     * Propuesta de asociación de las fotos del alcance (nunca asocia):
     * placa conocida → órdenes abiertas de ese vehículo (1: confirmar;
     * varias: elegir; ninguna: pendiente); sin placa → elegir el vehículo.
     */
    public function prompt(WorkOrderPhoto $anchor, string $phone, string $scope, ?string $reason = null): void
    {
        $anchor->loadMissing('store');
        $context = ConversationContext::workshop($anchor->store_id);
        $photos = $this->photos->scopePhotos($anchor, $scope);

        if ($photos->isEmpty()) {
            $this->reply($context, $phone, $this->notPending($anchor->fresh()));

            return;
        }

        if ($anchor->plate === null) {
            $this->sendVehicleChoice($anchor, $phone, $scope, $reason ?? 'missing');

            return;
        }

        // Solo las del mismo vehículo que la foto ancla (lo mismo que asociaría el botón).
        $photos = $photos->filter(fn (WorkOrderPhoto $p) => $p->plate === $anchor->plate)->values();
        $what = $this->what($photos);
        $header = '📷 ' . $this->label($photos) . " · {$anchor->plate}";
        $open = $this->queries->openOrders($anchor->store, $anchor->plate);
        $otherVehicles = $this->photos->openOrderVehicles($anchor->store)->contains(fn (array $v) => $v['vehicle']->plate !== $anchor->plate);

        if ($open->isEmpty()) {
            $body = "{$header}\nNo hay órdenes abiertas de {$anchor->plate} en el taller, así que " . $this->pendingUntil($photos, $anchor)
                . "\nCuando abras la orden, escribe «fotos pendientes» para asociarla.";

            $otherVehicles
                ? $this->buttons($context, $phone, $body, [
                    self::PREFIX . "x:{$anchor->id}:{$scope}" => 'Es otro vehículo',
                    self::PREFIX . "k:{$anchor->id}" => 'Dejar pendiente',
                ])
                : $this->reply($context, $phone, $body);

            return;
        }

        if ($open->count() === 1) {
            $order = $open->first();
            $buttons = [self::PREFIX . "a:{$anchor->id}:{$order->id}:{$scope}" => "Asociar a #{$order->id}"];
            if ($otherVehicles) {
                $buttons[self::PREFIX . "x:{$anchor->id}:{$scope}"] = 'Es otro vehículo';
            }
            $buttons[self::PREFIX . "k:{$anchor->id}"] = 'Dejar pendiente';

            $this->buttons($context, $phone, "{$header}\nHay una orden abierta de {$anchor->plate}: Orden #{$order->id} ({$this->orderLine($order)}).\n¿Asocio {$what} a esa orden? Las fotos no se envían al cliente.", $buttons);

            return;
        }

        $shown = $open->take(self::MAX_CHOICES);
        $rows = [];
        foreach ($shown as $order) {
            $rows[self::PREFIX . "a:{$anchor->id}:{$order->id}:{$scope}"] = "Orden #{$order->id} · {$this->orderLine($order)}";
        }
        if ($otherVehicles) {
            $rows[self::PREFIX . "x:{$anchor->id}:{$scope}"] = 'Es otro vehículo';
        }
        $rows[self::PREFIX . "k:{$anchor->id}"] = 'Dejar pendiente';

        $this->list($context, $phone, "{$header}\nHay {$open->count()} órdenes abiertas de {$anchor->plate}. ¿A cuál asocio {$what}? Elige en la lista; las fotos no se envían al cliente."
            . ($open->count() > $shown->count() ? " Se muestran las {$shown->count()} más antiguas." : ''), 'Elegir orden', $rows);
    }

    /**
     * El mecánico dice de qué placa son las fotos que YA envió (p. ej. «asocia
     * estas fotos a HSZ039»): se usan las fotos pendientes existentes, sin
     * pedir reenviarlas. «Estas» = el último envío pendiente de ESE gestor;
     * nunca fotos de otro gestor. Si ese envío ya está identificado con otra
     * placa (texto de la foto o botón), no se cambia. Si ese envío no tiene
     * placa y el gestor tiene otros envíos pendientes sin placa, se le pide
     * elegir el envío (botón existente «otro vehículo» por envío). Solo entonces se registra la placa como
     * identificación (con trazabilidad) y se envía la confirmación con
     * botones. Nunca asocia.
     *
     * @throws WorkOrderException
     */
    public function offerPendingForPlate(StoreManager $manager, string $plate, string $phone): array
    {
        $context = ConversationContext::workshop($manager->store_id);
        $plate = Vehicle::normalizePlate($plate);

        if (!Vehicle::isValidPlate($plate)) {
            throw new WorkOrderException('invalid_plate', 'La placa indicada no es válida: pide al mecánico que la confirme. No se cambió nada.');
        }

        // Envíos pendientes del gestor (la foto más reciente de cada uno), más recientes primero.
        $batches = WorkOrderPhoto::withoutGlobalScope('store')
            ->where('store_id', $manager->store_id)
            ->where('status', WorkOrderPhoto::STATUS_PENDING)
            ->where('sender_phone', $manager->phone)
            ->orderByDesc('id')
            ->get()
            ->unique(fn (WorkOrderPhoto $p) => $p->batch_id ?? "p{$p->id}")
            ->values();

        $anchor = $batches->first();

        if (!$anchor) {
            if ($this->photos->pending($manager->store)->isNotEmpty()) {
                $this->sendPendingList($manager, $phone);

                return ['status' => 'list_sent', 'message' => "Este mecánico no tiene fotos pendientes enviadas por él; se le envió la lista de pendientes del taller para que elija. No asocies nada."];
            }

            $this->reply($context, $phone, "No hay fotos pendientes en el taller para asociar a {$plate}. Envía las fotos como imagen con la placa en el texto de la foto.");

            return ['status' => 'none', 'message' => 'No hay fotos pendientes; el sistema ya se lo dijo al mecánico.'];
        }

        $photos = $this->photos->scopePhotos($anchor, WorkOrderPhotoService::SCOPE_BATCH);

        // Su último envío ya está identificado con OTRA placa: no se cambia por un mensaje.
        if ($anchor->plate !== null && $anchor->plate !== $plate) {
            $this->reply($context, $phone, '📷 ' . $this->label($photos) . " (tu último envío pendiente) ya " . ($photos->count() === 1 ? 'está identificada' : 'están identificadas') . " como {$anchor->plate}, no como {$plate}. No se cambió nada."
                . " Si de verdad son de {$plate}, escribe «fotos pendientes», elige la foto y pulsa «Es otro vehículo».");

            return ['status' => 'plate_conflict', 'message' => "El último envío del mecánico ya está identificado como {$anchor->plate}; no se cambió nada y el sistema ya se lo explicó."];
        }

        // Varios envíos pendientes sin identificar que podrían ser «estas»: elige el mecánico.
        $candidates = $batches->filter(fn (WorkOrderPhoto $p) => $p->plate === null)->values();

        if ($anchor->plate === null && $candidates->count() > 1) {
            $tz = $manager->store->localTimezone();
            $rows = [];
            foreach ($candidates->take(WhatsAppService::MAX_LIST_ROWS) as $last) {
                $sent = $this->photos->scopePhotos($last, WorkOrderPhotoService::SCOPE_BATCH);
                $rows[self::PREFIX . "x:{$last->id}:" . WorkOrderPhotoService::SCOPE_BATCH] = $this->label($sent) . ' · ' . $last->created_at->setTimezone($tz)->format('d/m H:i');
            }

            $this->list($context, $phone, "Tienes {$candidates->count()} envíos de fotos pendientes y no sé cuál es de {$plate}, así que no cambié nada. Elige el envío y luego el vehículo; nada se asocia sin tu confirmación.", 'Elegir envío', $rows);

            return ['status' => 'ambiguous', 'message' => 'El mecánico tiene varios envíos pendientes: se le envió la lista para que elija. No se cambió ni asoció nada.'];
        }

        $open = $this->queries->openOrders($manager->store, $plate);

        if ($open->isEmpty()) {
            $this->reply($context, $phone, '📷 ' . $this->label($photos) . ': ' . ($photos->count() === 1 ? 'sigue pendiente' : 'siguen pendientes')
                . ", porque no hay órdenes abiertas de {$plate} en el taller. No hace falta reenviarlas: cuando abras la orden, escribe «fotos pendientes» para asociarlas. Si la placa no es {$plate}, dime cuál es.");

            return ['status' => 'no_open_order', 'message' => "No hay órdenes abiertas de {$plate}; las fotos siguen pendientes y el sistema ya se lo explicó al mecánico."];
        }

        $this->photos->setPlate($anchor->id, $open->first()->vehicle_id, WorkOrderPhotoService::SCOPE_BATCH, $manager);
        $this->prompt($anchor->fresh(), $phone, WorkOrderPhotoService::SCOPE_BATCH);

        return ['status' => 'confirmation_sent', 'message' => "Se envió al mecánico la confirmación para asociar sus fotos pendientes a la orden abierta de {$plate} (o la lista si hay varias). NO están asociadas hasta que pulse el botón."];
    }

    /** Lista de fotos pendientes del taller (cualquier gestor activo). */
    public function sendPendingList(StoreManager $manager, string $phone): array
    {
        $context = ConversationContext::workshop($manager->store_id);
        $pending = $this->photos->pending($manager->store);

        if ($pending->isEmpty()) {
            $this->reply($context, $phone, 'No hay fotos pendientes en el taller. Para agregar fotos a una orden abierta, envíalas con la placa en el texto de la foto.');

            return ['status' => 'none', 'message' => 'No hay fotos pendientes; el sistema ya se lo dijo al mecánico.'];
        }

        $shown = $pending->take(WhatsAppService::MAX_LIST_ROWS);
        $tz = $manager->store->localTimezone();
        $rows = [];
        foreach ($shown as $photo) {
            $rows[self::PREFIX . "p:{$photo->id}"] = "Foto #{$photo->id} · " . ($photo->plate ?? 'sin placa') . ' · '
                . $photo->created_at->setTimezone($tz)->format('d/m H:i') . ($photo->sender ? " · {$photo->sender->name}" : '');
        }

        $this->list($context, $phone, "Hay {$pending->count()} " . ($pending->count() === 1 ? 'foto pendiente' : 'fotos pendientes')
            . ' en el taller (vencen a los ' . WorkOrderPhotoService::pendingDays() . ' días sin asociarse). Elige una para verla y asociarla a una orden abierta.'
            . ($pending->count() > $shown->count() ? " Se muestran las {$shown->count()} más recientes." : ''), 'Ver fotos', $rows);

        return ['status' => 'list_sent', 'message' => 'Se envió al mecánico la lista de fotos pendientes. Las asocia él con los botones: no digas que se asoció ninguna.'];
    }

    /**
     * Fotos de una orden pedidas por número o placa (herramienta de la IA y
     * atajo de texto). Con varias órdenes con fotos de la placa se envía la
     * lista para elegir: nunca se elige una sola.
     *
     * @throws WorkOrderException
     */
    public function offerOrderPhotos(StoreManager $manager, ?int $orderId, ?string $plate, string $phone): array
    {
        if ($orderId) {
            $this->sendOrderPhotos($manager, $this->queries->order($manager->store, $orderId), $phone);

            return ['status' => 'sent', 'message' => "El sistema envió al mecánico las fotos de la orden #{$orderId} (o le dijo que no tiene). No las describas."];
        }

        $plate = Vehicle::normalizePlate($plate);

        if ($plate === '') {
            throw new WorkOrderException('order_required', 'Indica el número de orden o la placa.');
        }

        $orders = $this->queries->vehicleHistory($manager->store, $plate)
            ->filter(fn (WorkOrder $order) => $this->photos->attachedTo($order)->isNotEmpty())
            ->values();

        if ($orders->isEmpty()) {
            $this->reply(ConversationContext::workshop($manager->store_id), $phone, "No hay fotos asociadas a órdenes de {$plate} en este taller.");

            return ['status' => 'none', 'message' => "No hay fotos de {$plate}; el sistema ya se lo dijo al mecánico."];
        }

        if ($orders->count() === 1) {
            $this->sendOrderPhotos($manager, $orders->first(), $phone);

            return ['status' => 'sent', 'message' => "El sistema envió al mecánico las fotos de la orden #{$orders->first()->id}. No las describas."];
        }

        $rows = [];
        foreach ($orders->take(WhatsAppService::MAX_LIST_ROWS) as $order) {
            $rows[self::PREFIX . "o:{$order->id}"] = "Orden #{$order->id} · " . WorkOrder::STATUSES[$order->status] . ' · ' . $this->photos->attachedTo($order)->count() . ' fotos';
        }
        $this->list(ConversationContext::workshop($manager->store_id), $phone, "Hay {$orders->count()} órdenes de {$plate} con fotos. ¿De cuál quieres verlas?", 'Elegir orden', $rows);

        return ['status' => 'choice_sent', 'message' => 'Se envió la lista de órdenes con fotos para que el mecánico elija. No elijas tú.'];
    }

    /** Reenvía las fotos de una orden (desde el disco privado) y, si está abierta, ofrece retirarlas. */
    public function sendOrderPhotos(StoreManager $manager, WorkOrder $order, string $phone): void
    {
        $order->loadMissing('vehicle');
        $context = ConversationContext::workshop($order->store_id);
        $photos = $this->photos->attachedTo($order);

        if ($photos->isEmpty()) {
            $this->reply($context, $phone, "La orden #{$order->id} ({$order->vehicle->plate}) no tiene fotos."
                . ($order->isOpen() ? ' Para agregarle fotos, envíalas con la placa en el texto de la foto.' : ''));

            return;
        }

        $shown = $photos->take(self::MAX_SHOWN);
        $tz = $manager->store->localTimezone();
        $failed = 0;

        foreach ($shown as $photo) {
            $caption = "Foto #{$photo->id} · Orden #{$order->id} · {$order->vehicle->plate}\n"
                . 'Enviada' . ($photo->sender ? " por {$photo->sender->name}" : '') . ' el ' . $photo->created_at->setTimezone($tz)->format('d/m H:i')
                . ($photo->attached_at ? ' · asociada' . ($photo->attachedBy ? " por {$photo->attachedBy->name}" : '') . ' el ' . $photo->attached_at->setTimezone($tz)->format('d/m H:i') : '')
                . (filled($photo->caption) ? "\nTexto: {$photo->caption}" : '');

            $this->resend($manager, $photo, $phone, $caption) || $failed++;
        }

        $summary = "Orden #{$order->id} ({$order->vehicle->plate}): {$photos->count()} " . ($photos->count() === 1 ? 'foto' : 'fotos')
            . ($photos->count() > $shown->count() ? ", se enviaron las {$shown->count()} primeras" : '') . '.'
            . ($failed ? " No pude enviarte {$failed}; pídelas de nuevo en unos minutos." : '');

        if (!$order->isOpen()) {
            $this->reply($context, $phone, "{$summary} La orden está finalizada: sus fotos ya no se pueden retirar.");

            return;
        }

        $rows = [];
        foreach ($shown as $photo) {
            $rows[self::PREFIX . "r:{$photo->id}:{$order->id}"] = "Retirar foto #{$photo->id}";
        }

        $this->list($context, $phone, "{$summary} Si alguna no corresponde a esta orden, elígela para retirarla (quedará pendiente para asociarla a otra).", 'Retirar foto', $rows);
    }

    private function handleKind(string $from, string $token, string $kind, ?string $wamid): void
    {
        $intake = app(WorkOrderPhotoIntake::class);
        $data = $intake->pullChoice($token, $from);

        if (!$data) {
            WhatsAppService::sendMessage($from, 'Esa imagen ya se procesó o pasó mucho tiempo. Si hace falta, envíala de nuevo.');

            return;
        }

        if ($kind === 'r') {
            $intake->receiveAsReceipt($from, $data['type'], $data['media_id'], $data['mime'], $data['wamid']);

            return;
        }

        if (!$intake->claims($from)) {
            WhatsAppService::sendMessage($from, 'Tu número ya no está autorizado en ningún taller activo: la foto no se guardó.');

            return;
        }

        // Mismo mecanismo de contexto que cualquier mensaje: con varios
        // contextos y ninguno activo se pide elegir y la imagen queda en espera.
        $resolution = app(ContextResolver::class)->resolve($from, new InboundMessage($data['caption'], $data['type'], $data['media_id'], $data['wamid']));

        if (!$resolution->hasContext()) {
            ContextMenu::send($from, $resolution->options, false);

            return;
        }

        $this->receiveInContext($resolution->context, $from, $data['type'], $data['media_id'], $data['mime'], $data['wamid'], $data['caption']);
    }

    /** Imagen en un contexto ya resuelto: foto del taller del contexto, o explicación si no es un taller. */
    public function receiveInContext(ConversationContext $context, string $from, string $type, ?string $mediaId, ?string $mimeType, ?string $wamid, ?string $caption): void
    {
        if ($context->isWorkshop()) {
            app(WorkOrderPhotoIntake::class)->receive($context, $from, $type, $mediaId, $mimeType, $wamid, $caption);

            return;
        }

        $text = "Estás conversando como «{$context->label()}», así que la imagen no se guardó. Para guardar fotos de un taller, escribe CAMBIAR, elige el taller y envía la foto de nuevo.";
        WhatsAppService::sendMessage($from, $text, $this->save($context, $from, 'assistant', $text)->id);
    }

    private function attach(ConversationContext $context, StoreManager $manager, WorkOrderPhoto $photo, int $orderId, string $scope, string $from, ?string $wamid): void
    {
        try {
            $result = $this->photos->attach($photo->id, $orderId, $scope, $manager);
        } catch (WorkOrderException $e) {
            Log::info('WORKSHOP_PHOTO_ATTACH_REJECTED', ['message_id' => $wamid, 'photo_id' => $photo->id, 'order_id' => $orderId, 'reason' => $e->errorCode]);
            $this->reply($context, $from, $e->getMessage());
            $this->repromptIfPending($photo, $from, $e->errorCode);

            return;
        }

        $order = $result['order'];
        $count = $result['photos']->count();
        Log::info('WORKSHOP_PHOTO_ATTACHED', ['message_id' => $wamid, 'order_id' => $order->id, 'photos' => $count, 'manager_id' => $manager->id]);

        $this->reply($context, $from, '✅ ' . ($count === 1 ? "Foto #{$result['photos']->first()->id} asociada" : "{$count} fotos asociadas")
            . " a la Orden #{$order->id} ({$order->vehicle->plate}). No se envían al cliente ni van en el informe.\n"
            . "Para verlas o retirar alguna, escribe «fotos orden {$order->id}». Puedes seguir agregando trabajos o finalizar la orden cuando termines.");
    }

    private function choosePlate(ConversationContext $context, StoreManager $manager, WorkOrderPhoto $photo, int $vehicleId, string $scope, string $from): void
    {
        try {
            $this->photos->setPlate($photo->id, $vehicleId, $scope, $manager);
        } catch (WorkOrderException $e) {
            $this->reply($context, $from, $e->getMessage());
            $this->repromptIfPending($photo, $from, $e->errorCode);

            return;
        }

        $this->prompt($photo->fresh(), $from, $scope);
    }

    private function keep(ConversationContext $context, WorkOrderPhoto $photo, string $from): void
    {
        if (!$photo->isPending()) {
            $this->reply($context, $from, $this->notPending($photo));

            return;
        }

        $this->reply($context, $from, "Listo: la foto #{$photo->id} sigue pendiente hasta el {$this->date($photo, $this->photos->expiresAt($photo))}. Cuando quieras asociarla, escribe «fotos pendientes».");
    }

    private function showPending(ConversationContext $context, StoreManager $manager, WorkOrderPhoto $photo, string $from): void
    {
        if (!$photo->isPending()) {
            $this->reply($context, $from, $this->notPending($photo));

            return;
        }

        $photo->loadMissing('sender');
        $tz = $manager->store->localTimezone();
        $caption = "Foto #{$photo->id} · " . ($photo->plate ?? 'sin placa') . "\nEnviada" . ($photo->sender ? " por {$photo->sender->name}" : '')
            . ' el ' . $photo->created_at->setTimezone($tz)->format('d/m H:i') . (filled($photo->caption) ? "\nTexto: {$photo->caption}" : '');

        if (!$this->resend($manager, $photo, $from, $caption)) {
            $this->reply($context, $from, "No pude enviarte la foto #{$photo->id}. Intenta de nuevo en unos minutos; sigue pendiente.");

            return;
        }

        $this->prompt($photo, $from, WorkOrderPhotoService::SCOPE_SINGLE);
    }

    private function detach(ConversationContext $context, StoreManager $manager, WorkOrderPhoto $photo, int $orderId, string $from, ?string $wamid): void
    {
        try {
            $photo = $this->photos->detach($photo->id, $orderId, $manager);
        } catch (WorkOrderException $e) {
            Log::info('WORKSHOP_PHOTO_DETACH_REJECTED', ['message_id' => $wamid, 'photo_id' => $photo->id, 'order_id' => $orderId, 'reason' => $e->errorCode]);
            $this->reply($context, $from, $e->getMessage());

            return;
        }

        Log::info('WORKSHOP_PHOTO_DETACHED', ['message_id' => $wamid, 'photo_id' => $photo->id, 'order_id' => $orderId, 'manager_id' => $manager->id]);
        $this->reply($context, $from, "↩️ Foto #{$photo->id} retirada de la Orden #{$orderId}. Quedó pendiente hasta el {$this->date($photo, $this->photos->expiresAt($photo))}: puedes asociarla a otra orden abierta.");
        $this->prompt($photo, $from, WorkOrderPhotoService::SCOPE_SINGLE);
    }

    /** Lista de vehículos con órdenes abiertas para indicar de cuál es la foto. */
    private function sendVehicleChoice(WorkOrderPhoto $anchor, string $phone, string $scope, string $reason): void
    {
        $anchor->loadMissing('store');
        $context = ConversationContext::workshop($anchor->store_id);
        $photos = $this->photos->scopePhotos($anchor, $scope);

        if ($photos->isEmpty()) {
            $this->reply($context, $phone, $this->notPending($anchor->fresh()));

            return;
        }

        $header = '📷 ' . $this->label($photos);
        $why = match ($reason) {
            'ambiguous' => 'El texto menciona varias placas y no sé de cuál es.',
            'other' => 'Indica de qué vehículo es.',
            default => 'No encontré la placa en el texto de la foto.',
        };

        $vehicles = $this->photos->openOrderVehicles($anchor->store)
            ->reject(fn (array $v) => $reason === 'other' && $v['vehicle']->plate === $anchor->plate)
            ->values();

        if ($vehicles->isEmpty()) {
            $this->reply($context, $phone, "{$header}\n{$why} No hay " . ($reason === 'other' ? 'otros vehículos con ' : '') . 'órdenes abiertas en el taller, así que ' . $this->pendingUntil($photos, $anchor)
                . "\nCuando abras la orden, escribe «fotos pendientes» para asociarla. Consejo: escribe la placa en el texto de la foto.");

            return;
        }

        $rows = [];
        foreach ($vehicles->take(self::MAX_CHOICES + 1) as $item) {
            $rows[self::PREFIX . "v:{$anchor->id}:{$item['vehicle']->id}:{$scope}"] = $item['vehicle']->plate . ' · ' . $item['open'] . ($item['open'] === 1 ? ' orden abierta' : ' órdenes abiertas');
        }
        $rows[self::PREFIX . "k:{$anchor->id}"] = 'Dejar pendiente';

        $this->list($context, $phone, "{$header}\n{$why} ¿De qué vehículo " . ($photos->count() === 1 ? 'es' : 'son') . '? Solo aparecen vehículos con órdenes abiertas.', 'Elegir vehículo', $rows);
    }

    /** Sube la foto desde el disco privado y la envía a $phone (con trazabilidad). */
    private function resend(StoreManager $manager, WorkOrderPhoto $photo, string $phone, string $caption): bool
    {
        if (blank($photo->path)) {
            return false;
        }

        $mediaId = WhatsAppService::uploadMedia($photo->path, $photo->mime_type);
        $sent = $mediaId !== null
            && WhatsAppService::sendImage($phone, $mediaId, $caption, $this->save(ConversationContext::workshop($photo->store_id), $phone, 'assistant', "📷 [Foto #{$photo->id} reenviada]")->id);

        if ($sent) {
            $this->photos->recordResent($photo, $manager);
        } else {
            Log::warning('WORKSHOP_PHOTO_RESEND_FAILED', ['photo_id' => $photo->id, 'step' => $mediaId === null ? 'upload' : 'send']);
        }

        return $sent;
    }

    private function repromptIfPending(WorkOrderPhoto $photo, string $from, string $errorCode): void
    {
        $fresh = $photo->fresh();

        if ($fresh?->isPending() && in_array($errorCode, ['order_not_open', 'plate_mismatch', 'order_not_found', 'vehicle_without_open_orders', 'plate_required'], true)) {
            $this->prompt($fresh, $from, WorkOrderPhotoService::SCOPE_SINGLE);
        }
    }

    /** @return array{0: ?ConversationContext, 1: ?StoreManager} */
    private function authorize(string $from, int $storeId): array
    {
        $context = $this->identity->authorizeContext($this->identity->resolve($from), "store:{$storeId}");
        $manager = $context ? StoreManager::with('store')->where('store_id', $storeId)->where('phone', Phone::normalize($from))->where('is_active', true)->first() : null;

        return $manager ? [$context, $manager] : [null, null];
    }

    private function reject(string $from, ?string $wamid, string $reason): void
    {
        Log::warning('WORKSHOP_PHOTO_BUTTON_REJECTED', ['message_id' => $wamid, 'reason' => $reason]);
        WhatsAppService::sendMessage($from, 'Esa opción ya no está disponible para tu número.');
    }

    private function notPending(?WorkOrderPhoto $photo): string
    {
        return match (true) {
            $photo === null => 'Esa foto ya no está disponible.',
            $photo->isAttached() => "La foto #{$photo->id} ya está asociada a la Orden #{$photo->work_order_id}. No se cambió nada.",
            default => "La foto #{$photo->id} venció sin asociarse y se eliminó. Envíala de nuevo si la necesitas.",
        };
    }

    /** «Foto #12» / «3 fotos (#10, #11 y #12)». */
    private function label(Collection $photos): string
    {
        if ($photos->count() === 1) {
            return "Foto #{$photos->first()->id}";
        }

        $ids = $photos->pluck('id')->map(fn ($id) => "#{$id}");

        return "{$photos->count()} fotos (" . $ids->slice(0, -1)->implode(', ') . ' y ' . $ids->last() . ')';
    }

    private function what(Collection $photos): string
    {
        return $photos->count() === 1 ? 'la foto' : "las {$photos->count()} fotos";
    }

    private function pendingUntil(Collection $photos, WorkOrderPhoto $anchor): string
    {
        $until = $this->date($anchor, $this->photos->expiresAt($photos->sortBy('pending_since')->first()));

        return $photos->count() === 1 ? "la foto quedó pendiente hasta el {$until}." : "las fotos quedaron pendientes hasta el {$until}.";
    }

    private function date(WorkOrderPhoto $photo, ?\Carbon\CarbonInterface $at): string
    {
        $photo->loadMissing('store');

        return $at ? $at->copy()->setTimezone($photo->store->localTimezone())->format('d/m') : '—';
    }

    private function orderLine(WorkOrder $order): string
    {
        $order->loadMissing(['items', 'createdByManager', 'store']);
        $items = $order->items->count();

        return 'abierta el ' . $order->created_at->setTimezone($order->store->localTimezone())->format('d/m')
            . ($order->createdByManager ? " por {$order->createdByManager->name}" : '')
            . ' · ' . ($items === 1 ? '1 trabajo' : "{$items} trabajos");
    }

    private function buttons(ConversationContext $context, string $phone, string $body, array $buttons): void
    {
        WhatsAppService::sendButtons($phone, $body, $buttons, $this->save($context, $phone, 'assistant', $body)->id);
    }

    private function list(ConversationContext $context, string $phone, string $body, string $label, array $rows): void
    {
        WhatsAppService::sendList($phone, $body, $label, $rows, $this->save($context, $phone, 'assistant', $body)->id);
    }

    private function reply(ConversationContext $context, string $phone, string $text): void
    {
        WhatsAppService::sendMessage($phone, $text, $this->save($context, $phone, 'assistant', $text)->id);
    }

    private function save(ConversationContext $context, string $phone, string $role, string $content): WhatsAppMessage
    {
        return WhatsAppMessage::create([...$context->attributes(), 'customer_phone' => $phone, 'role' => $role, 'content' => $content]);
    }
}
