<?php

namespace App\Services\Workshop;

use App\Models\StoreManager;
use App\Models\WhatsAppMessage;
use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;
use App\Services\Conversations\ConversationContext;
use App\Services\Identity\IdentityService;
use App\Services\WhatsAppService;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Teléfono del cliente desde un contacto compartido por WhatsApp (mensaje de
 * tipo `contacts`), atendido SIN IA:
 *
 * 1. El backend extrae los teléfonos válidos de la tarjeta y la guarda en
 *    caché ligada al remitente y al taller (TTL_MINUTES).
 * 2. Con varios teléfonos, el mecánico elige uno; con uno solo se ofrece.
 * 3. El mecánico elige el destino (sendTargets): la propuesta EN FOCO (si
 *    puede recibir el teléfono) o, si no hay, órdenes ABIERTAS (la que está
 *    trabajando o las del taller agrupadas por placa). Nunca se mezclan ni
 *    se ofrecen órdenes finalizadas. Si ya tenía otro teléfono, se pide
 *    confirmación.
 * 4. Se aplica con las operaciones existentes: WorkOrderDraftService::revise
 *    (foco, versión, validaciones) o WorkOrderService::updateCustomer (que
 *    anula la autorización del informe si cambia el teléfono).
 *
 * Los botones solo llevan un token y el índice del teléfono: el número sale
 * siempre de la tarjeta guardada, nunca del id recibido, así que un id
 * manipulado no puede asignar un teléfono que no estaba en el contacto.
 *
 * Ids: woc:p:{token}:{i}                      elegir teléfono
 *      woc:t:{token}:{i}:{d|o}{id}:{versión}  elegir propuesta u orden
 *      woc:c:{token}:{i}:{d|o}{id}:{versión}  confirmar reemplazo
 *      woc:x:{token}                          cancelar
 */
class WorkshopContactHandler
{
    public const PREFIX = 'woc:';
    public const TTL_MINUTES = 30;
    public const MAX_CONTACTS = 10;
    public const MAX_PHONES = 10;
    public const MAX_ORDERS = 8;

    private const PATTERN = '/^woc:(p|t|c|x):([a-f0-9]{16})(?::(\d{1,2}))?(?::([do])(\d+):(\d+))?$/';

    public function __construct(
        private readonly IdentityService $identity,
        private readonly WorkOrderDraftService $drafts,
        private readonly WorkOrderService $orders,
        private readonly WorkOrderReportService $reports,
        private readonly WorkshopQueryService $queries,
        private readonly WorkshopButtonHandler $buttons,
    ) {}

    public static function handles(?string $replyId): bool
    {
        return $replyId !== null && str_starts_with($replyId, self::PREFIX);
    }

    /**
     * Solo lo necesario del `message.contacts` de Meta (nombre y teléfonos),
     * acotado, para no encolar ni guardar el resto de la tarjeta.
     *
     * @return list<array{name: ?string, phones: list<array{phone: ?string, wa_id: ?string}>}>
     */
    public static function sanitize(mixed $contacts): array
    {
        if (!is_array($contacts)) {
            return [];
        }

        $clean = [];
        foreach (array_slice(array_values(array_filter($contacts, 'is_array')), 0, self::MAX_CONTACTS) as $contact) {
            // Objeto `name` de Meta, o texto si ya pasó por aquí (idempotente).
            $name = $contact['name'] ?? [];
            $formatted = match (true) {
                is_string($name) => $name,
                is_array($name) => $name['formatted_name'] ?? trim(($name['first_name'] ?? '') . ' ' . ($name['last_name'] ?? '')),
                default => null,
            };

            $phones = [];
            foreach (array_slice(array_values(array_filter((array) ($contact['phones'] ?? []), 'is_array')), 0, self::MAX_PHONES) as $phone) {
                $phones[] = [
                    'phone' => is_scalar($phone['phone'] ?? null) ? (string) $phone['phone'] : null,
                    'wa_id' => is_scalar($phone['wa_id'] ?? null) ? (string) $phone['wa_id'] : null,
                ];
            }

            $clean[] = ['name' => is_string($formatted) && trim($formatted) !== '' ? mb_substr(trim($formatted), 0, 100) : null, 'phones' => $phones];
        }

        return $clean;
    }

    /**
     * Teléfonos válidos (normalizados, sin repetir) con el nombre de su
     * contacto. Se prefiere wa_id (incluye el código de país) si es válido.
     *
     * @return list<array{name: ?string, phone: string}>
     */
    public static function options(array $contacts): array
    {
        $options = [];
        foreach (self::sanitize($contacts) as $contact) {
            foreach ($contact['phones'] as $phone) {
                $candidate = Phone::isValid($phone['wa_id']) ? Phone::normalize($phone['wa_id']) : Phone::normalize($phone['phone']);

                if (Phone::isValid($candidate) && !isset($options[$candidate])) {
                    $options[$candidate] = ['name' => $contact['name'], 'phone' => $candidate];
                }
            }
        }

        return array_slice(array_values($options), 0, WhatsAppService::MAX_LIST_ROWS - 1);
    }

    /** Contacto compartido en el contexto de un taller. */
    public function receive(string $from, ConversationContext $context, array $contacts, ?string $wamid): void
    {
        $manager = $this->manager($from, $context->storeId);

        if (!$manager) {
            Log::info('WORKSHOP_CONTACT_IGNORED', ['message_id' => $wamid, 'reason' => 'not_authorized']);

            return;
        }

        $options = self::options($contacts);
        $names = array_values(array_filter(array_column(self::sanitize($contacts), 'name')));
        $this->save($context, $from, 'user', '📇 [Contacto compartido]' . ($names !== [] ? ' ' . implode(', ', $names) : ''));

        if ($options === []) {
            Log::info('WORKSHOP_CONTACT_NO_PHONE', ['message_id' => $wamid]);
            $this->reply($context, $from, 'El contacto compartido no tiene un teléfono válido (se esperan de ' . Phone::MIN_DIGITS . ' a ' . Phone::MAX_DIGITS
                . ' dígitos, con código de país). Puedes escribirme el número del cliente.');

            return;
        }

        $token = substr(hash('sha256', $wamid ?? bin2hex(random_bytes(16))), 0, 16);
        Cache::put($this->key($token), ['from' => Phone::normalize($from), 'store_id' => $manager->store_id, 'options' => $options], now()->addMinutes(self::TTL_MINUTES));
        Log::info('WORKSHOP_CONTACT_RECEIVED', ['message_id' => $wamid, 'phones' => count($options)]);

        if (count($options) === 1) {
            $this->sendTargets($context, $manager, $token, 0, $options[0]);

            return;
        }

        $rows = [];
        foreach ($options as $i => $option) {
            $rows[self::PREFIX . "p:{$token}:{$i}"] = '+' . $option['phone'] . ($option['name'] ? " · {$option['name']}" : '');
        }

        $body = 'El contacto tiene varios teléfonos. ¿Cuál es el del cliente?';
        $message = $this->save($context, $from, 'assistant', $body);
        WhatsAppService::sendList($from, $body, 'Elegir teléfono', $rows + [self::PREFIX . "x:{$token}" => 'Cancelar'], $message->id);
    }

    public function handle(string $from, string $replyId, ?string $wamid, ?string $title = null): void
    {
        $button = preg_match(self::PATTERN, $replyId, $m) ? [
            'action' => $m[1],
            'token' => $m[2],
            'index' => isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null,
            'kind' => $m[4] ?? null,
            'target' => isset($m[5]) ? (int) $m[5] : null,
            'version' => isset($m[6]) ? (int) $m[6] : null,
        ] : null;

        $card = $button ? Cache::get($this->key($button['token'])) : null;
        $manager = is_array($card) && $card['from'] === Phone::normalize($from) ? $this->manager($from, $card['store_id']) : null;
        $option = $manager && $button['index'] !== null ? ($card['options'][$button['index']] ?? null) : null;

        if (!$manager || ($button['action'] !== 'x' && !$option)) {
            Log::warning('WORKSHOP_CONTACT_BUTTON_REJECTED', ['message_id' => $wamid, 'reason' => $button ? 'not_available' : 'malformed']);
            WhatsAppService::sendMessage($from, 'Esa opción ya no está disponible. Si quieres asignar el contacto, compártelo de nuevo.');

            return;
        }

        $context = ConversationContext::workshop($manager->store_id);
        $this->save($context, $from, 'user', '[Botón] ' . ($title ?: $button['action']));

        if ($button['action'] === 'x') {
            Cache::forget($this->key($button['token']));
            $this->reply($context, $from, 'Listo, no se asignó el contacto.');

            return;
        }

        if ($button['action'] === 'p') {
            $this->sendTargets($context, $manager, $button['token'], $button['index'], $option);

            return;
        }

        if (!$button['kind']) {
            WhatsAppService::sendMessage($from, 'Esa opción ya no está disponible. Si quieres asignar el contacto, compártelo de nuevo.');

            return;
        }

        $actor = WorkOrderActor::whatsapp($manager, $wamid);

        try {
            $this->assign($context, $manager, $actor, $button, $option);
        } catch (WorkOrderException $e) {
            $this->reply($context, $from, $e->getMessage());
        }
    }

    /**
     * Destinos válidos para el contacto, a partir del foco (H-06), sin
     * mezclar propuestas con órdenes de otras placas o estados:
     * 1. propuesta EN FOCO que puede recibir el teléfono → solo esa;
     * 2. si no, la orden ABIERTA en la que este gestor operó recientemente
     *    (la abrió o la cambió en los últimos TTL_MINUTES), si es una sola → solo esa;
     * 3. si no, las órdenes ABIERTAS del taller, agrupadas por placa.
     * Nunca órdenes finalizadas: su teléfono se agrega por mensaje
     * («el teléfono de la orden #N es …»).
     */
    private function sendTargets(ConversationContext $context, StoreManager $manager, string $token, int $index, array $option): void
    {
        $actor = WorkOrderActor::whatsapp($manager);
        $rows = [];
        $orderRow = fn (WorkOrder $order) => [self::PREFIX . "t:{$token}:{$index}:o{$order->id}:{$order->revision}"
            => "Orden #{$order->id} · {$order->vehicle->plate} · abierta · " . ($order->customer_phone ? "tel {$order->customer_phone}" : 'sin teléfono')];

        $focus = $this->drafts->focusFor($actor);

        if ($focus && $this->acceptsPhone($focus, $manager)) {
            $rows[self::PREFIX . "t:{$token}:{$index}:d{$focus->id}:{$focus->version}"] = $this->drafts->proposalLabel($focus) . ' · ' . ($focus->data['plate'] ?? 'sin placa')
                . ' · ' . match ($focus->status) {
                    WorkOrderDraft::CORRECTING => 'en corrección',
                    WorkOrderDraft::PROPOSED => 'vista previa enviada',
                    default => 'faltan datos',
                };
            $question = '¿Lo asigno a la propuesta en curso? (aún no es una orden)';
            $label = 'Elegir propuesta';
        } else {
            $label = 'Elegir orden';
            $open = $this->queries->orders($manager->store)->open()->reorder()->orderByDesc('updated_at')->orderByDesc('id')->get();
            $recent = $open->filter(fn (WorkOrder $o) => $o->created_by_store_manager_id === $manager->id && $o->updated_at >= now()->subMinutes(self::TTL_MINUTES))->values();
            $targets = $recent->count() === 1
                ? $recent
                : $open->sortBy(fn (WorkOrder $o) => [$o->vehicle->plate, $o->id])->values()->take(self::MAX_ORDERS);

            foreach ($targets as $order) {
                $rows += $orderRow($order);
            }

            $plates = $targets->map(fn (WorkOrder $o) => $o->vehicle->plate)->unique();
            $question = match (true) {
                $recent->count() === 1 => "¿Lo asigno a la Orden #{$targets->first()->id} ({$targets->first()->vehicle->plate}), en la que estás trabajando?",
                $plates->count() > 1 => "Hay órdenes abiertas de {$plates->count()} placas (" . $plates->implode(', ') . '): elige la orden.'
                    . ($open->count() > $targets->count() ? " Se muestran {$targets->count()} de {$open->count()}." : ''),
                default => '¿A qué orden abierta lo asigno?',
            };
        }

        if ($rows === []) {
            Cache::forget($this->key($token));
            $this->reply($context, $manager->phone, 'No hay una propuesta esperando datos ni órdenes abiertas a las que asignar el contacto. '
                . 'Si es para una propuesta pendiente, pulsa «Corregir» en ella y vuelve a compartir el contacto; para una orden finalizada, escríbeme «el teléfono de la orden #N es …».');

            return;
        }

        $body = "Cliente: {$this->describe($option)}\n{$question} Solo se cambia el teléfono del cliente"
            . ($option['name'] ? ' y, si no tiene uno, su nombre' : '') . '.';
        $message = $this->save($context, $manager->phone, 'assistant', $body);
        WhatsAppService::sendList($manager->phone, $body, $label, $rows + [self::PREFIX . "x:{$token}" => 'Cancelar'], $message->id);
    }

    /** @throws WorkOrderException */
    private function assign(ConversationContext $context, StoreManager $manager, WorkOrderActor $actor, array $button, array $option): void
    {
        $confirmed = $button['action'] === 'c';
        $target = "{$button['kind']}{$button['target']}:{$button['version']}";

        if ($button['kind'] === 'd') {
            // Solo una propuesta activa de ESTE mecánico; revise() exige además foco y versión.
            $draft = $this->drafts->activeById($actor, $button['target'])
                ?? throw new WorkOrderException('not_found', 'Esa propuesta ya no está pendiente. Comparte el contacto de nuevo.');
            $current = $draft->data['customer_phone'] ?? null;

            if (!$confirmed && filled($current) && $current !== $option['phone']) {
                $this->askReplace($context, $manager->phone, $button['token'], $button['index'], $target, "la propuesta #{$draft->id}", $current, $option);

                return;
            }

            $changes = ['customer_phone' => $option['phone']] + $this->nameChange($draft->data['customer_name'] ?? null, $option, $confirmed);
            $proposal = $this->drafts->revise($draft, $button['version'], $actor, $changes);
            Cache::forget($this->key($button['token']));

            // El texto nombra el botón real de la vista previa («Abrir orden» o «Abrir otra»).
            $fresh = $proposal->draft->fresh();
            $this->reply($context, $manager->phone, "Cliente {$this->describe(['name' => $fresh->data['customer_name'] ?? null, 'phone' => $option['phone']])} asignado a la propuesta #{$fresh->id}. " . ($fresh->status === \App\Models\WorkOrderDraft::COLLECTING
                ? 'A la propuesta todavía le faltan datos: revisa el mensaje siguiente.'
                : 'Revisa la nueva vista previa: la orden se abre solo al pulsar «' . array_values($this->drafts->buttons($fresh))[0] . '».'));

            if (!$this->drafts->sendPreview($proposal->draft->fresh(), $manager->phone)) {
                $this->reply($context, $manager->phone, \App\Services\AI\Tools\WorkshopTools::PREVIEW_FAILED_NOTICE);
            }

            return;
        }

        // Orden registrada: solo del taller del mecánico, en la revisión que vio.
        $order = $this->queries->order($manager->store, $button['target']);

        if ($order->revision !== $button['version']) {
            throw new WorkOrderException('stale_version', "La orden #{$order->id} cambió desde que se mostró la lista. Comparte el contacto de nuevo.");
        }

        if (!$confirmed && filled($order->customer_phone) && $order->customer_phone !== $option['phone']) {
            $this->askReplace($context, $manager->phone, $button['token'], $button['index'], $target, "la orden #{$order->id}", $order->customer_phone, $option);

            return;
        }

        $changes = ['customer_phone' => $option['phone']] + $this->nameChange($order->customer_name, $option, $confirmed);
        $updated = $this->orders->updateCustomer($order, $actor, $changes);
        Cache::forget($this->key($button['token']));

        if ($updated->revision === $order->revision) {
            $this->reply($context, $manager->phone, "La orden #{$order->id} ya tenía ese cliente: no cambió nada.");

            return;
        }

        $authorized = $this->reports->isAuthorized($updated);
        $this->reply($context, $manager->phone, "Cliente de la orden #{$updated->id} actualizado: {$this->describe(['name' => $updated->customer_name, 'phone' => $option['phone']])}. El informe NO se envió."
            . ($authorized ? '' : ' Confirma por separado si el cliente autorizó recibirlo.'));

        if (!$authorized) {
            $this->buttons->sendAuthorizationPrompt($updated, $manager->phone);
        }
    }

    private function askReplace(ConversationContext $context, string $phone, string $token, int $index, string $target, string $what, string $current, array $option): void
    {
        $body = ucfirst($what) . " ya tiene el teléfono {$current}. ¿Reemplazarlo por {$this->describe($option)}?"
            . (str_contains($what, 'orden') ? ' La autorización del informe se anula y tendrás que declararla de nuevo.' : '');
        $message = $this->save($context, $phone, 'assistant', $body);

        WhatsAppService::sendButtons($phone, $body, [
            self::PREFIX . "c:{$token}:{$index}:{$target}" => 'Reemplazar',
            self::PREFIX . "x:{$token}" => 'Cancelar',
        ], $message->id);
    }

    /**
     * Nombre y teléfono son datos del mismo contacto. El nombre de la
     * tarjeta (inferido) solo completa un nombre vacío: un nombre ya
     * registrado para ese teléfono (dado por el mecánico) tiene prioridad.
     * Solo lo reemplaza junto con el teléfono, cuando el mecánico confirma
     * «Reemplazar» (el nombre anterior era del contacto anterior).
     */
    private function nameChange(?string $currentName, array $option, bool $confirmed): array
    {
        return filled($option['name']) && (blank($currentName) || $confirmed) ? ['customer_name' => $option['name']] : [];
    }

    /** En corrección o con vista previa (en foco) siempre; con datos pendientes, solo si lo pedido incluye el teléfono. */
    private function acceptsPhone(WorkOrderDraft $draft, StoreManager $manager): bool
    {
        return in_array($draft->status, [WorkOrderDraft::CORRECTING, WorkOrderDraft::PROPOSED], true)
            || in_array('customer_phone', $this->drafts->requestedFields($draft, $manager->store), true);
    }

    private function manager(string $from, ?int $storeId): ?StoreManager
    {
        if (!$storeId || !$this->identity->authorizeContext($this->identity->resolve($from), "store:{$storeId}")) {
            return null;
        }

        return StoreManager::with('store')->where('store_id', $storeId)->where('phone', Phone::normalize($from))->where('is_active', true)->first();
    }

    private function describe(array $option): string
    {
        return ($option['name'] ? "{$option['name']} — " : '') . $option['phone'];
    }

    private function key(string $token): string
    {
        return "workshop-contact-card:{$token}";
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
