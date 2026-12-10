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
 * nuevo nunca modifica un borrador existente: solo update_work_order_draft,
 * y solo cuando el backend lo habilitó (datos pedidos o «Corregir»).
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
            ToolResult::fn(self::UPDATE_DRAFT, 'Cambia la propuesta pendiente indicada (draft_id y version vigentes, ver PROPUESTA PENDIENTE). Solo funciona si el sistema pidió datos faltantes o si el mecánico pulsó «Corregir». Envía solo los campos que cambian; services reemplaza la lista completa de trabajos.', [
                'type' => 'object',
                'properties' => [
                    'draft_id' => ['type' => 'integer'],
                    'version' => ['type' => 'integer'],
                    ...$fields,
                ],
                'required' => ['draft_id', 'version'],
            ]),
            ToolResult::fn(self::SHOW_DRAFT, 'Reenvía al mecánico su propuesta pendiente (solo lectura): la vista previa vigente con sus botones o, si faltan datos, qué falta y un botón para cancelarla. Úsala si pide ver su propuesta o dice que no recibió los botones.', [
                'type' => 'object',
                'properties' => ['draft_id' => ['type' => 'integer', 'description' => 'Opcional: id de la propuesta pendiente.']],
            ]),
            ToolResult::fn(self::DISCARD_DRAFT, 'Descarta la propuesta pendiente (no registrada) si el mecánico lo pide.', ['type' => 'object', 'properties' => new \stdClass]),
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
            ToolResult::fn(self::FIND_WORK_ORDERS, 'Consulta órdenes registradas por ESTE taller (más recientes primero), opcionalmente por placa.', [
                'type' => 'object',
                'properties' => [
                    'plate' => ['type' => 'string'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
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
- Cada mensaje nuevo es una orden nueva: nunca lo mezcles con una propuesta pendiente. Si hay una pendiente, el mecánico debe aprobarla o cancelarla primero.
- Obligatorio: placa y al menos un trabajo. La fecha por defecto es hoy. Si falta algo, pide SOLO eso (ver "Falta" en PROPUESTA PENDIENTE). Cuando responda, usa update_work_order_draft con el draft_id, la version y ÚNICAMENTE los campos que faltan. Si su mensaje no responde exactamente a lo pedido (trae otra placa, trabajos, otro cliente u otros datos), NO actualices: pregúntale si es una orden nueva; en ese caso debe cancelar la pendiente. No preguntes por los opcionales.
- Si pide ver su propuesta o dice que no le llegaron los botones, usa show_pending_draft. La vista previa la envía el sistema: no afirmes que llegó; dile que la revise.
- Para corregir, el mecánico debe pulsar «Corregir» en la vista previa vigente; entonces usa update_work_order_draft con los cambios. Sin ese botón la corrección se rechaza: indícale que lo pulse.
- La autorización del cliente para recibir el informe NO la decides tú: solo existe si el mecánico pulsa el botón correspondiente, después de registrar la orden.
- Para órdenes ya registradas: set_work_order_customer (teléfono/nombre), request_report_authorization y send_work_order_report.
- Informa los resultados tal como los devuelve la tool. Solo puedes consultar órdenes de este taller.
TXT;

        $pending = $this->drafts->activeFor($this->actor);

        if (!$pending) {
            return $rules . "\n\n### PROPUESTA PENDIENTE\nNinguna.";
        }

        $state = match ($pending->status) {
            WorkOrderDraft::COLLECTING => 'faltan datos. Falta: ' . $this->drafts->fieldLabels($this->drafts->requestedFields($pending, $this->actor->store)) . ' (solo se puede completar eso)',
            WorkOrderDraft::CORRECTING => 'el mecánico pulsó «Corregir»: espera su corrección',
            default => 'vista previa enviada; espera Aprobar, Corregir o Cancelar',
        };

        return $rules . "\n\n### PROPUESTA PENDIENTE\ndraft_id={$pending->id}, version={$pending->version}, estado: {$state}.\nDatos: "
            . json_encode($pending->data, JSON_UNESCAPED_UNICODE);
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
                self::DISCARD_DRAFT => $this->discard(),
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

        try {
            $proposal = $this->drafts->propose($this->actor, $args);
        } catch (WorkOrderException $e) {
            if ($e->errorCode === 'pending_draft') {
                // Se le recuerda la propuesta pendiente para que la decida.
                $this->previewDraftId = $this->drafts->activeFor($this->actor)?->id;
            }

            return ToolResult::fromException($e);
        }

        // Reproceso del mismo mensaje: nada nuevo que mostrar.
        if (!$proposal->changed) {
            return ToolResult::ok(['status' => 'already_proposed', 'draft_id' => $proposal->draft->id, 'version' => $proposal->draft->version]);
        }

        $this->runDraft = $proposal->draft;

        return $this->proposalResult($proposal);
    }

    private function update(array $args): array
    {
        $draft = $this->drafts->activeFor($this->actor);

        // Solo el borrador indicado, y solo si es el pendiente de este mecánico.
        if (!$draft || $draft->id !== (int) ($args['draft_id'] ?? 0)) {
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
        $draft = $this->drafts->activeFor($this->actor);

        if (!$draft) {
            return ToolResult::error('no_draft', 'No hay propuestas pendientes.');
        }
        // Solo la propuesta pendiente de ESTE mecánico, en este taller.
        if (filled($args['draft_id'] ?? null) && (int) $args['draft_id'] !== $draft->id) {
            return ToolResult::error('not_found', 'Esa propuesta no está pendiente.');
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

    private function discard(): array
    {
        $pending = $this->drafts->activeFor($this->actor);

        if (!$pending) {
            return ToolResult::error('no_draft', 'No hay propuestas pendientes.');
        }

        $this->drafts->reject($pending, null, $this->actor);

        return ToolResult::ok(['status' => 'discarded', 'message' => 'Propuesta descartada. No se registró ninguna orden.']);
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
        $limit = min(20, max(1, (int) ($args['limit'] ?? 5)));
        $query = $this->queries->orders($this->actor->store);

        if (filled($args['plate'] ?? null)) {
            $query->whereHas('vehicle', fn ($q) => $q->where('plate', Vehicle::normalizePlate($args['plate'])));
        }

        return ToolResult::ok(['orders' => $query->limit($limit)->get()->map(fn (WorkOrder $o) => $this->summary($o))->all()]);
    }

    private function summary(WorkOrder $order): array
    {
        $order->loadMissing(['vehicle', 'items']);

        return [
            'order_id' => $order->id,
            'plate' => $order->vehicle->plate,
            'service_date' => $order->service_date->format('Y-m-d'),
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
