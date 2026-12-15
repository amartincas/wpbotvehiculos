<?php

namespace App\Services\AI\Tools;

use App\Models\StoreManager;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;
use App\Services\Workshop\WorkOrderActor;
use App\Services\Workshop\WorkOrderDraftService;
use App\Services\Workshop\WorkOrderException;
use App\Services\Workshop\WorkOrderReportService;
use App\Services\Workshop\WorkOrderService;
use App\Services\Workshop\WorkshopButtonHandler;
use App\Services\Workshop\WorkshopQueryService;

/**
 * Tools del personal de un taller (contexto workshop). El taller y el
 * mecánico los fija el sistema; una orden ajena responde not_found.
 *
 * La IA NO registra órdenes ni declara autorizaciones: solo propone datos.
 * El backend arma la vista previa y la orden se crea únicamente cuando el
 * mecánico pulsa el botón de aprobación (WorkshopButtonHandler). Un mensaje
 * nuevo nunca modifica un borrador existente: crea una propuesta nueva,
 * aunque haya otras pendientes (también de la misma placa). Solo
 * update_work_order_draft cambia un borrador, y solo el que está en foco
 * (datos pedidos o «Corregir»; ver WorkOrderDraftService::focusFor).
 */
class WorkshopTools implements AgentTools
{
    public const PROPOSE_WORK_ORDER = 'propose_work_order';
    public const UPDATE_DRAFT = 'update_work_order_draft';
    public const DISCARD_DRAFT = 'discard_work_order_draft';
    public const SHOW_DRAFT = 'show_pending_draft';
    public const SET_CUSTOMER = 'set_work_order_customer';
    public const REQUEST_AUTHORIZATION = 'request_report_authorization';
    public const SEND_REPORT = 'send_work_order_report';
    public const FIND_WORK_ORDERS = 'find_work_orders';

    private readonly WorkOrderActor $actor;

    /** Borrador creado en ESTA respuesta (un mensaje = una sola propuesta). */
    private ?WorkOrderDraft $runDraft = null;

    /** Borrador cuya vista previa se envía al terminar la respuesta. */
    private ?int $previewDraftId = null;

    /** Versiones ya entregadas en esta respuesta ("id:versión"): sin duplicados. */
    private array $previewed = [];

    public function __construct(
        private readonly StoreManager $manager,
        ?string $messageId,
        private readonly WorkOrderService $orders,
        private readonly WorkOrderReportService $reports,
        private readonly WorkshopQueryService $queries,
        private readonly WorkOrderDraftService $drafts,
        private readonly WorkshopButtonHandler $buttons,
    ) {
        $this->actor = WorkOrderActor::whatsapp($manager, $messageId);
    }

    public function definitions(): array
    {
        $fields = [
            'plate' => ['type' => 'string', 'description' => 'Placa del vehículo, p. ej. ABC123.'],
            'service_date' => ['type' => 'string', 'description' => 'Fecha del mantenimiento YYYY-MM-DD. Omitir si es hoy.'],
            'services' => ['type' => 'array', 'description' => 'Trabajos del vehículo en esta orden.', 'items' => [
                'type' => 'object',
                'properties' => [
                    'description' => ['type' => 'string'],
                    'cost' => ['type' => 'number', 'description' => 'Costo en pesos, sin separadores. Omitir si no se indicó.'],
                ],
                'required' => ['description'],
            ]],
            'mileage' => ['type' => 'integer', 'description' => 'Kilometraje.'],
            'customer_phone' => ['type' => 'string', 'description' => 'WhatsApp del cliente con código de país (57…).'],
            'customer_name' => ['type' => 'string'],
            'brand' => ['type' => 'string'],
            'model' => ['type' => 'string'],
            'year' => ['type' => 'integer'],
            'notes' => ['type' => 'string', 'description' => 'Observaciones.'],
            'next_service_date' => ['type' => 'string', 'description' => 'Próximo mantenimiento YYYY-MM-DD.'],
            'next_service_mileage' => ['type' => 'integer', 'description' => 'Próximo mantenimiento en km.'],
        ];

        return [
            ToolResult::fn(self::PROPOSE_WORK_ORDER, 'Propone una orden de trabajo NUEVA para UN vehículo con todos sus trabajos. NO la registra: el sistema envía la vista previa con botones y el mecánico la aprueba. No sirve para corregir ni completar una propuesta existente.', [
                'type' => 'object',
                'properties' => [
                    'vehicle_count' => ['type' => 'integer', 'description' => 'Cuántos vehículos distintos menciona el mensaje o audio. Si es más de 1 no se propone nada.'],
                    ...$fields,
                ],
                'required' => ['vehicle_count'],
            ]),
            ToolResult::fn(self::UPDATE_DRAFT, 'Cambia la propuesta EN FOCO (draft_id y version vigentes, ver PROPUESTAS PENDIENTES). Solo funciona si el sistema le pidió datos faltantes o si el mecánico pulsó «Corregir» en ella. Envía solo los campos que cambian; services reemplaza la lista completa de trabajos.', [
                'type' => 'object',
                'properties' => [
                    'draft_id' => ['type' => 'integer'],
                    'version' => ['type' => 'integer'],
                    ...$fields,
                ],
                'required' => ['draft_id', 'version'],
            ]),
            ToolResult::fn(self::SHOW_DRAFT, 'Reenvía al mecánico una propuesta pendiente (solo lectura): la vista previa vigente con sus botones o, si faltan datos, qué falta y un botón para cancelarla. Úsala si pide ver su propuesta o dice que no recibió los botones. Si tiene varias y no dice cuál, llámala sin draft_id y el sistema devuelve la lista para preguntarle.', [
                'type' => 'object',
                'properties' => ['draft_id' => ['type' => 'integer', 'description' => 'Id de la propuesta pendiente. Obligatorio si hay varias.']],
            ]),
            ToolResult::fn(self::DISCARD_DRAFT, 'Descarta una propuesta pendiente (no registrada) si el mecánico lo pide. Si tiene varias, indica cuál con draft_id; nunca descartes una que no pidió.', [
                'type' => 'object',
                'properties' => ['draft_id' => ['type' => 'integer', 'description' => 'Id de la propuesta a descartar. Obligatorio si hay varias.']],
            ]),
            ToolResult::fn(self::SET_CUSTOMER, 'Agrega o corrige el teléfono/nombre del cliente de una orden YA registrada (no crea otra orden ni envía el informe). Si queda teléfono sin autorización, el sistema le envía al mecánico botones para declararla.', [
                'type' => 'object',
                'properties' => [
                    'order_id' => ['type' => 'integer'],
                    'customer_phone' => ['type' => 'string'],
                    'customer_name' => ['type' => 'string'],
                ],
                'required' => ['order_id', 'customer_phone'],
            ]),
            ToolResult::fn(self::REQUEST_AUTHORIZATION, 'Envía al mecánico los botones para declarar si el cliente autorizó recibir el informe de una orden registrada.', [
                'type' => 'object',
                'properties' => ['order_id' => ['type' => 'integer']],
                'required' => ['order_id'],
            ]),
            ToolResult::fn(self::SEND_REPORT, 'Solicita enviar (o reintentar) el informe de una orden registrada. Requiere teléfono y la declaración de autorización hecha con botón.', [
                'type' => 'object',
                'properties' => ['order_id' => ['type' => 'integer']],
                'required' => ['order_id'],
            ]),
            ToolResult::fn(self::FIND_WORK_ORDERS, 'Consulta órdenes registradas por ESTE taller (más recientes primero por fecha de servicio). Los filtros son opcionales y se aplican todos juntos. Devuelve una página de órdenes y, calculado sobre TODAS las coincidencias: count, total_sum (suma de los costos conocidos), total_is_partial, orders_without_cost, orders_with_partial_cost, has_more y next_offset; con placa, también last_mileage. Para contar o sumar usa count y total_sum, nunca sumes tú. total_sum null significa que no hay costos registrados, NO que el total sea $0. Si total_is_partial es true, el total NO es la facturación completa: dilo. Si has_more es true hay más órdenes: pide la siguiente página con offset=next_offset. last_mileage es el último kilometraje de todo el historial del vehículo en este taller, sin importar los demás filtros. «Atendidas» = date_basis service_date; «registradas» = created_at.', [
                'type' => 'object',
                'properties' => [
                    'plate' => ['type' => 'string', 'description' => 'Placa del vehículo.'],
                    'order_id' => ['type' => 'integer', 'description' => 'Número de orden.'],
                    'customer' => ['type' => 'string', 'description' => 'Nombre del cliente (coincidencia parcial, mínimo 3 letras) o teléfono: con 10 o más dígitos se acepta con o sin código de país; con 7 a 9 dígitos solo coincide el número exacto.'],
                    'date_from' => ['type' => 'string', 'description' => 'Inicio del periodo YYYY-MM-DD, inclusivo, fecha local del taller.'],
                    'date_to' => ['type' => 'string', 'description' => 'Fin del periodo YYYY-MM-DD, inclusivo. Por defecto hoy. Requiere date_from; máximo ' . WorkshopQueryService::MAX_RANGE_DAYS . ' días.'],
                    'date_basis' => ['type' => 'string', 'enum' => [WorkshopQueryService::BASIS_SERVICE, WorkshopQueryService::BASIS_CREATED], 'description' => 'service_date = fecha en que se atendió (por defecto); created_at = fecha en que se registró en el sistema.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => WorkshopQueryService::MAX_LIMIT, 'description' => 'Órdenes por página (por defecto ' . WorkshopQueryService::DEFAULT_LIMIT . ').'],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Órdenes a saltar (paginación): usa next_offset.'],
                ],
            ]),
        ];
    }

    public function instructions(): string
    {
        $rules = <<<'TXT'
### ÓRDENES DE TRABAJO (personal del taller)
- Tú NO registras órdenes. Extrae los datos y usa propose_work_order: el sistema envía la vista previa con botones (Aprobar, Corregir, Cancelar) y la orden se registra SOLO cuando el mecánico pulsa «Aprobar». Nunca digas que la orden quedó registrada.
- Todos los trabajos de UN vehículo (aunque vengan en un solo audio) van en UNA sola propuesta. Si el mensaje o audio menciona VARIOS vehículos, no propongas nada: pide que envíe cada vehículo por separado.
- Cada mensaje que describe trabajos realizados es una orden NUEVA: usa propose_work_order aunque haya propuestas pendientes, incluso de la misma placa. Nunca lo mezcles con una pendiente, nunca pidas cancelar otra propuesta para registrar la nueva y nunca canceles una sin que el mecánico lo pida. Cada propuesta tiene sus propios botones.
- Si el mecánico dice que es una orden nueva, distinta o adicional, propón la nueva orden con los datos de su mensaje o audio.
- Obligatorio: placa y al menos un trabajo. La fecha por defecto es hoy. Si a la propuesta EN FOCO le falta algo, pide SOLO eso (ver "Falta"). Cuando responda, usa update_work_order_draft con su draft_id, su version y ÚNICAMENTE los campos que faltan. Si su mensaje no responde exactamente a lo pedido (trae otra placa, trabajos, otro cliente u otros datos), NO actualices: es una orden nueva, usa propose_work_order. No preguntes por los opcionales.
- Solo la propuesta marcada EN FOCO acepta cambios por mensaje. Las demás se deciden con sus botones.
- Si pide ver su propuesta o dice que no le llegaron los botones, usa show_pending_draft (con draft_id si tiene varias). La vista previa la envía el sistema: no afirmes que llegó; dile que la revise.
- Para corregir, el mecánico debe pulsar «Corregir» en la vista previa vigente de ESA propuesta; entonces queda EN FOCO y usas update_work_order_draft con los cambios. Sin ese botón la corrección se rechaza: indícale que lo pulse.
- La autorización del cliente para recibir el informe NO la decides tú: solo existe si el mecánico pulsa el botón correspondiente, después de registrar la orden.
- Para órdenes ya registradas: set_work_order_customer (teléfono/nombre), request_report_authorization y send_work_order_report.
- Informa los resultados tal como los devuelve la tool. Solo puedes consultar órdenes de este taller.
- Ante CUALQUIER pregunta sobre órdenes, trabajos, historial, kilometraje o totales, llama find_work_orders en ESTE turno, aunque en la conversación ya haya una respuesta anterior: los datos cambian y la placa puede ser otra. Nunca afirmes que no hay órdenes sin haber consultado.
- Si la consulta no encuentra órdenes, di qué placa (o filtro) buscaste y pide al mecánico que la confirme: una placa dictada por audio puede transcribirse mal.
- No repitas como tuyos los mensajes que el sistema envía al pulsar botones (p. ej. «Esa propuesta ya fue aprobada, cancelada o venció»). Una orden ya registrada no se corrige por este medio (solo su teléfono o nombre de cliente con set_work_order_customer): si piden corregir otro dato, explícalo.
TXT;

        $pending = $this->drafts->activeListFor($this->actor);

        if ($pending->isEmpty()) {
            return $rules . "\n\n### PROPUESTAS PENDIENTES\nNinguna.";
        }

        $focusId = $this->drafts->focusFor($this->actor)?->id;
        $lines = $pending->map(function (WorkOrderDraft $draft) use ($focusId) {
            $state = match ($draft->status) {
                WorkOrderDraft::COLLECTING => 'faltan datos. Falta: ' . $this->drafts->fieldLabels($this->drafts->requestedFields($draft, $this->actor->store)) . ' (solo se puede completar eso)',
                WorkOrderDraft::CORRECTING => 'el mecánico pulsó «Corregir»: espera su corrección',
                default => 'vista previa enviada; espera Aprobar, Corregir o Cancelar con sus botones',
            };

            return "- draft_id={$draft->id}, version={$draft->version}" . ($draft->id === $focusId ? ' [EN FOCO]' : '')
                . ", estado: {$state}.\n  Datos: " . json_encode($draft->data, JSON_UNESCAPED_UNICODE);
        });

        return $rules . "\n\n### PROPUESTAS PENDIENTES (más recientes primero)\n" . $lines->implode("\n")
            . ($focusId ? '' : "\nNinguna está EN FOCO: un mensaje no puede cambiar ninguna; un mensaje con trabajos es una orden nueva.");
    }

    /**
     * Al terminar la respuesta se envía (una sola vez) la vista previa
     * vigente. Si WhatsApp la rechaza, devuelve un aviso para el mecánico.
     */
    public function finish(): ?string
    {
        if (!$this->previewDraftId) {
            return null;
        }

        $draft = WorkOrderDraft::withoutGlobalScope('store')->find($this->previewDraftId);
        $this->previewDraftId = null;

        if (!$draft || !$draft->isActive() || $draft->status === WorkOrderDraft::COLLECTING) {
            return null;
        }

        return $this->deliver($draft) ? null : self::PREVIEW_FAILED_NOTICE;
    }

    public const PREVIEW_FAILED_NOTICE = '⚠️ No pude enviarte la vista previa con los botones. La propuesta sigue pendiente y no se registró nada: escribe «ver propuesta» para que te la reenvíe.';

    /** Envía la vista previa vigente salvo que ya se haya entregado en esta respuesta. */
    private function deliver(WorkOrderDraft $draft): bool
    {
        $key = "{$draft->id}:{$draft->version}:{$draft->status}";

        if (isset($this->previewed[$key])) {
            return true;
        }

        $sent = $this->drafts->sendPreview($draft, $this->manager->phone);
        if ($sent) {
            $this->previewed[$key] = true;
        }

        return $sent;
    }

    public function execute(string $name, string $argumentsJson): array
    {
        $args = ToolResult::decode($argumentsJson);

        if ($args === null) {
            return ToolResult::error('invalid_arguments', 'Argumentos inválidos.');
        }

        try {
            return match ($name) {
                self::PROPOSE_WORK_ORDER => $this->propose($args),
                self::UPDATE_DRAFT => $this->update($args),
                self::DISCARD_DRAFT => $this->discard($args),
                self::SHOW_DRAFT => $this->show($args),
                self::SET_CUSTOMER => $this->setCustomer($args),
                self::REQUEST_AUTHORIZATION => $this->requestAuthorization($args),
                self::SEND_REPORT => $this->sendReport($args),
                self::FIND_WORK_ORDERS => $this->find($args),
                default => ToolResult::error('unknown_tool', "Tool desconocida: {$name}"),
            };
        } catch (WorkOrderException $e) {
            return ToolResult::fromException($e);
        }
    }

    private function propose(array $args): array
    {
        if ((int) ($args['vehicle_count'] ?? 1) > 1) {
            return ToolResult::error('multiple_vehicles', 'El mensaje menciona varios vehículos. No se propuso nada: pide al mecánico que envíe cada vehículo por separado.');
        }

        // Una sola propuesta por mensaje: una segunda llamada en la misma
        // respuesta anula la primera (captura ambigua) y no crea otra.
        if ($this->runDraft) {
            $this->drafts->reject($this->runDraft, null, $this->actor);
            $samePlate = filled($args['plate'] ?? null) && Vehicle::normalizePlate($args['plate']) === ($this->runDraft->data['plate'] ?? null);
            $this->runDraft = null;
            $this->previewDraftId = null;

            return $samePlate
                ? ToolResult::error('single_proposal', 'Se anuló la propuesta de este mensaje: todos los trabajos de un vehículo deben ir en UNA sola llamada a propose_work_order. Vuelve a proponer una sola vez con todos los trabajos.')
                : ToolResult::error('multiple_vehicles', 'El mensaje describe varios vehículos: se anuló la propuesta y no se registró nada. Pide al mecánico que envíe cada vehículo por separado.');
        }

        // Independiente de las pendientes: nunca las cancela ni las modifica.
        $proposal = $this->drafts->propose($this->actor, $args);

        // Reproceso del mismo mensaje: nada nuevo que mostrar.
        if (!$proposal->changed) {
            return ToolResult::ok(['status' => 'already_proposed', 'draft_id' => $proposal->draft->id, 'version' => $proposal->draft->version]);
        }

        $this->runDraft = $proposal->draft;

        return $this->proposalResult($proposal);
    }

    private function update(array $args): array
    {
        // Solo el borrador indicado, y solo si es una propuesta pendiente de
        // este mecánico (el servicio exige además que esté en foco).
        $draft = $this->drafts->activeById($this->actor, (int) ($args['draft_id'] ?? 0));

        if (!$draft) {
            return ToolResult::error('not_found', 'Esa propuesta no está pendiente.');
        }

        try {
            $proposal = $this->drafts->revise($draft, (int) ($args['version'] ?? 0), $this->actor, array_diff_key($args, array_flip(['draft_id', 'version'])));
        } catch (WorkOrderException $e) {
            if ($e->errorCode === 'stale_version') {
                $this->previewDraftId = $draft->id;
            }

            return ToolResult::fromException($e);
        }

        return $this->proposalResult($proposal);
    }

    private function proposalResult(\App\Services\Workshop\DraftProposal $proposal): array
    {
        if (!$proposal->isComplete()) {
            return ToolResult::ok([
                'status' => 'incomplete',
                'draft_id' => $proposal->draft->id,
                'version' => $proposal->draft->version,
                'missing' => $proposal->missing,
                'errors' => $proposal->errors,
                'message' => 'No se registró nada. Pide solo lo que falta o corrige lo inválido.',
            ]);
        }

        $this->previewDraftId = $proposal->draft->id;

        return ToolResult::ok([
            'status' => 'preview_queued',
            'draft_id' => $proposal->draft->id,
            'version' => $proposal->draft->version,
            'message' => 'El sistema enviará la vista previa con botones al terminar tu respuesta (no afirmes que ya llegó; si falla, el sistema avisa). La orden NO está registrada hasta que el mecánico pulse «Aprobar». Responde en una frase pidiéndole que la revise.',
        ]);
    }

    /** Solo lectura: no cambia versión, datos ni estado. */
    private function show(array $args): array
    {
        $draft = $this->chosenDraft($args);

        if (is_array($draft)) {
            return $draft;
        }

        if ($this->previewDraftId === $draft->id) {
            $this->previewDraftId = null;
        }

        if (!$this->deliver($draft)) {
            return ToolResult::error('delivery_failed', 'WhatsApp no entregó el mensaje. La propuesta sigue pendiente y no se registró nada; pide al mecánico que lo intente de nuevo en unos minutos.');
        }

        return ToolResult::ok($draft->status === WorkOrderDraft::COLLECTING
            ? ['status' => 'missing_data_shown', 'draft_id' => $draft->id, 'version' => $draft->version, 'missing' => $this->drafts->fieldLabels($this->drafts->requestedFields($draft, $this->actor->store))]
            : ['status' => 'preview_resent', 'draft_id' => $draft->id, 'version' => $draft->version]);
    }

    private function discard(array $args): array
    {
        $pending = $this->chosenDraft($args);

        if (is_array($pending)) {
            return $pending;
        }

        $this->drafts->reject($pending, null, $this->actor);

        return ToolResult::ok(['status' => 'discarded', 'draft_id' => $pending->id, 'message' => 'Propuesta descartada. No se registró ninguna orden. Las demás propuestas pendientes siguen igual.']);
    }

    /**
     * Propuesta pendiente de ESTE mecánico indicada por draft_id; sin id,
     * solo si tiene exactamente una. Si no, devuelve el resultado de error
     * (con la lista, para preguntarle cuál).
     */
    private function chosenDraft(array $args): WorkOrderDraft|array
    {
        $pending = $this->drafts->activeListFor($this->actor);

        if ($pending->isNotEmpty() && filled($args['draft_id'] ?? null)) {
            return $this->drafts->activeById($this->actor, (int) $args['draft_id'])
                ?? ToolResult::error('not_found', 'Esa propuesta no está pendiente.');
        }

        return match ($pending->count()) {
            0 => ToolResult::error('no_draft', 'No hay propuestas pendientes.'),
            1 => $pending->first(),
            default => ToolResult::error('draft_required', 'Hay varias propuestas pendientes: pregunta al mecánico cuál y vuelve a llamar con su draft_id.', [
                'drafts' => $pending->map(fn (WorkOrderDraft $d) => ['draft_id' => $d->id, 'plate' => $d->data['plate'] ?? null, 'status' => $d->status])->all(),
            ]),
        };
    }

    private function setCustomer(array $args): array
    {
        $order = $this->queries->order($this->actor->store, (int) ($args['order_id'] ?? 0));
        $order = $this->orders->updateCustomer($order, $this->actor, $args);
        $authorized = $this->reports->isAuthorized($order);

        if (!$authorized) {
            $this->buttons->sendAuthorizationPrompt($order, $this->manager->phone);
        }

        return ToolResult::ok([
            'order' => $this->summary($order),
            'report_authorized' => $authorized,
            'message' => $authorized
                ? 'Cliente actualizado. El informe NO se envió: usa send_work_order_report si el mecánico lo pide.'
                : 'Cliente actualizado. Se enviaron al mecánico botones para declarar si el cliente autorizó el informe; sin esa declaración no se envía.',
        ]);
    }

    private function requestAuthorization(array $args): array
    {
        $order = $this->queries->order($this->actor->store, (int) ($args['order_id'] ?? 0));

        if (!$order->customer_phone) {
            return ToolResult::error('missing_phone', 'La orden no tiene teléfono del cliente.');
        }

        $this->buttons->sendAuthorizationPrompt($order, $this->manager->phone);

        return ToolResult::ok(['status' => 'buttons_sent', 'message' => 'Se enviaron al mecánico los botones para declarar la autorización.']);
    }

    private function sendReport(array $args): array
    {
        $order = $this->queries->order($this->actor->store, (int) ($args['order_id'] ?? 0));
        $result = $this->reports->request($order, $this->actor);

        if ($result->code === \App\Services\Workshop\ReportRequestResult::NOT_AUTHORIZED) {
            $this->buttons->sendAuthorizationPrompt($order, $this->manager->phone);

            return ToolResult::error($result->code, ($this->reports->authorizationProblem($order) ?? $result->message()) . ' Se enviaron al mecánico los botones para declararla.');
        }

        return $result->ok()
            ? ToolResult::ok(['status' => $result->code, 'message' => $result->message()])
            : ToolResult::error($result->code, $result->message());
    }

    private function find(array $args): array
    {
        $result = $this->queries->search($this->actor->store, $args);
        $result['orders'] = $result['orders']->map(fn (WorkOrder $o) => $this->summary($o))->all();

        if ($result['last_mileage'] === null && !isset($result['filters']['plate'])) {
            unset($result['last_mileage']);
        }

        return ToolResult::ok($result);
    }

    private function summary(WorkOrder $order): array
    {
        $order->loadMissing(['vehicle', 'items']);

        return [
            'order_id' => $order->id,
            'plate' => $order->vehicle->plate,
            'service_date' => $order->service_date->format('Y-m-d'),
            'created_at' => $order->created_at?->setTimezone($this->actor->store->localTimezone())->format('Y-m-d H:i'),
            'mileage' => $order->mileage,
            'services' => $order->items->map(fn ($i) => ['description' => $i->description, 'cost' => $i->cost !== null ? (float) $i->cost : null])->all(),
            'total' => $order->total(),
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'report_status' => $order->report_status,
            'report_authorized' => $this->reports->isAuthorized($order),
        ];
    }
}
