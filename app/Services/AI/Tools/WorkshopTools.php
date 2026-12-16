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
 * El backend arma la vista previa y la orden se ABRE únicamente cuando el
 * mecánico pulsa «Abrir orden» (WorkshopButtonHandler). Tampoco finaliza:
 * finalize_work_order solo pide al backend el resumen con el botón
 * «Finalizar» (o la lista si hay varias abiertas de la placa). Un mensaje
 * nuevo nunca modifica un borrador existente: crea una propuesta nueva,
 * aunque haya otras pendientes (también de la misma placa). Solo
 * update_work_order_draft cambia un borrador, y solo el que está en foco
 * (datos pedidos o «Corregir»; ver WorkOrderDraftService::focusFor).
 *
 * Cambios a una orden ABIERTA: propose_work_order_changes solo prepara la
 * propuesta (WorkOrderAmendmentService); el backend resuelve la orden (lista
 * si hay varias abiertas de la placa), envía la vista previa completa y
 * guarda únicamente cuando el mecánico pulsa «Guardar cambios».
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
    public const FINALIZE_WORK_ORDER = 'finalize_work_order';
    public const PROPOSE_CHANGES = 'propose_work_order_changes';
    public const SHOW_PENDING_PHOTOS = 'show_pending_photos';
    public const SHOW_ORDER_PHOTOS = 'show_work_order_photos';

    private readonly WorkOrderActor $actor;

    /** Borrador creado en ESTA respuesta (un mensaje = una sola propuesta). */
    private ?WorkOrderDraft $runDraft = null;

    /** Borrador cuya vista previa se envía al terminar la respuesta. */
    private ?int $previewDraftId = null;

    /** Propuestas de cambios cuya vista previa se envía al terminar la respuesta. */
    private array $amendmentPreviews = [];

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
            ToolResult::fn(self::PROPOSE_WORK_ORDER, 'Propone ABRIR una orden de trabajo NUEVA para UN vehículo al iniciar la intervención (los trabajos son opcionales; si ya los dijo, inclúyelos todos). NO la abre: el sistema envía la vista previa con botones y el mecánico pulsa «Abrir orden». No sirve para corregir ni completar una propuesta existente, ni para cambiar una orden ya abierta (usa propose_work_order_changes).', [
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
            ToolResult::fn(self::SEND_REPORT, 'Solicita enviar (o reintentar tras un fallo) el informe de una orden registrada. Requiere teléfono y la declaración de autorización hecha con botón. Para REENVIAR un informe ya entregado usa resend=true: NO lo reenvía, solo envía al mecánico el botón «Reenviar informe» para que lo confirme.', [
                'type' => 'object',
                'properties' => [
                    'order_id' => ['type' => 'integer'],
                    'resend' => ['type' => 'boolean', 'description' => 'true para ofrecer el botón de reenvío de un informe ya enviado.'],
                ],
                'required' => ['order_id'],
            ]),
            ToolResult::fn(self::FINALIZE_WORK_ORDER, 'Pide FINALIZAR una orden abierta cuando el mecánico lo solicita. NO la finaliza: el sistema le envía el resumen con el botón «Finalizar» y solo se finaliza si lo pulsa. Si hay varias órdenes abiertas de la placa, el sistema le envía la lista para que elija: nunca elijas tú. Exige al menos un trabajo.', [
                'type' => 'object',
                'properties' => [
                    'order_id' => ['type' => 'integer', 'description' => 'Número de orden, si el mecánico lo dijo.'],
                    'plate' => ['type' => 'string', 'description' => 'Placa, si no dijo el número de orden.'],
                ],
            ]),
            ToolResult::fn(self::PROPOSE_CHANGES, 'Propone CAMBIOS a una orden ABIERTA ya existente: agregar, editar o eliminar trabajos, kilometraje, observaciones o próximo mantenimiento. NO guarda nada: el sistema envía la vista previa completa de cómo quedará la orden con «Guardar cambios», «Corregir» y «Descartar», y solo se guarda si el mecánico pulsa «Guardar cambios». Si hay varias órdenes abiertas de la placa, el sistema envía la lista para que el mecánico elija: nunca elijas tú. Envía en una sola llamada TODOS los cambios que pidió; tras «Corregir», vuelve a llamarla con la lista completa y definitiva (reemplaza la propuesta anterior). No cambia placa ni teléfono del cliente. Una orden finalizada no admite cambios.', [
                'type' => 'object',
                'properties' => [
                    'order_id' => ['type' => 'integer', 'description' => 'Número de orden, si el mecánico lo dijo.'],
                    'plate' => ['type' => 'string', 'description' => 'Placa, si no dijo el número de orden.'],
                    'changes' => ['type' => 'array', 'description' => 'Cambios. Las posiciones son el número del trabajo (position) en la versión ACTUAL de la orden según find_work_orders, no el resultado de otros cambios de esta lista.', 'items' => [
                        'type' => 'object',
                        'properties' => [
                            'op' => ['type' => 'string', 'enum' => \App\Services\Workshop\WorkOrderAmendmentService::OPERATIONS, 'description' => 'add_item (agrega un trabajo), edit_item (cambia descripción y/o costo del trabajo position), remove_item (elimina el trabajo position), set_mileage, set_notes (REEMPLAZA las observaciones completas; vacío las borra), append_notes (agrega texto al final de las observaciones actuales), set_next_service (fecha y/o km del próximo mantenimiento; solo lo que se indique).'],
                            'position' => ['type' => 'integer', 'description' => 'edit_item / remove_item: número del trabajo.'],
                            'description' => ['type' => 'string', 'description' => 'add_item / edit_item.'],
                            'cost' => ['type' => ['number', 'null'], 'description' => 'add_item / edit_item: costo en pesos sin separadores; null lo quita.'],
                            'mileage' => ['type' => ['integer', 'null'], 'description' => 'set_mileage: kilometraje; set_next_service: km del próximo mantenimiento.'],
                            'notes' => ['type' => 'string', 'description' => 'set_notes / append_notes: texto EXACTO dictado por el mecánico.'],
                            'date' => ['type' => ['string', 'null'], 'description' => 'set_next_service: fecha YYYY-MM-DD.'],
                        ],
                        'required' => ['op'],
                    ]],
                ],
                'required' => ['changes'],
            ]),
            ToolResult::fn(self::SHOW_PENDING_PHOTOS, 'Envía al mecánico la lista de fotos PENDIENTES del taller (recibidas y aún sin asociar a una orden) para que elija una, la vea y la asocie con botones. No asocia nada: las asocia el mecánico con los botones del sistema.', [
                'type' => 'object',
                'properties' => new \stdClass,
            ]),
            ToolResult::fn(self::SHOW_ORDER_PHOTOS, 'Reenvía al mecánico las fotos asociadas a una orden (y, si la orden está abierta, la opción de retirar alguna). Si indica una placa con varias órdenes con fotos, el sistema envía la lista para que elija: nunca elijas tú.', [
                'type' => 'object',
                'properties' => [
                    'order_id' => ['type' => 'integer', 'description' => 'Número de orden, si el mecánico lo dijo.'],
                    'plate' => ['type' => 'string', 'description' => 'Placa, si no dijo el número de orden.'],
                ],
            ]),
            ToolResult::fn(self::FIND_WORK_ORDERS, 'Consulta órdenes registradas por ESTE taller (más recientes primero por fecha de servicio). Los filtros son opcionales y se aplican todos juntos. Devuelve una página de órdenes y, calculado sobre TODAS las coincidencias: count, total_sum (suma de los costos conocidos), total_is_partial, orders_without_cost, orders_with_partial_cost, has_more y next_offset; con placa, también last_mileage. Para contar o sumar usa count y total_sum, nunca sumes tú. total_sum null significa que no hay costos registrados, NO que el total sea $0. Si total_is_partial es true, el total NO es la facturación completa: dilo. Si has_more es true hay más órdenes: pide la siguiente página con offset=next_offset. last_mileage es el último kilometraje de todo el historial del vehículo en este taller, sin importar los demás filtros. «Atendidas» = date_basis service_date; «registradas» = created_at.', [
                'type' => 'object',
                'properties' => [
                    'plate' => ['type' => 'string', 'description' => 'Placa del vehículo.'],
                    'order_id' => ['type' => 'integer', 'description' => 'Número de orden.'],
                    'status' => ['type' => 'string', 'enum' => array_keys(WorkOrder::STATUSES), 'description' => 'open = abiertas (intervención en curso); finalized = finalizadas.'],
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
- Tú NO abres órdenes. Al iniciar una intervención extrae los datos y usa propose_work_order: el sistema envía la vista previa con botones (Abrir orden, Corregir, Cancelar) y la orden se abre SOLO cuando el mecánico pulsa «Abrir orden» («Abrir otra» si ya hay órdenes abiertas de esa placa). Nunca digas que la orden quedó abierta o registrada.
- Una orden abierta sigue en curso; finalizarla es una acción explícita del mecánico: si lo pide, usa finalize_work_order (el sistema envía el botón «Finalizar»). Nunca digas que una orden quedó finalizada sin ese botón. Si hay varias órdenes abiertas de la misma placa, nunca elijas una (ni la más reciente): el sistema envía la lista.
- El informe al cliente solo se envía cuando la orden está FINALIZADA.
- Todos los trabajos de UN vehículo (aunque vengan en un solo audio) van en UNA sola propuesta. Si el mensaje o audio menciona VARIOS vehículos, no propongas nada: pide que envíe cada vehículo por separado.
- Cada mensaje que describe trabajos realizados es una orden NUEVA (salvo que pida agregarlos o cambiarlos en una orden YA ABIERTA: ver CAMBIOS A ÓRDENES ABIERTAS): usa propose_work_order aunque haya propuestas pendientes, incluso de la misma placa. Nunca lo mezcles con una pendiente, nunca pidas cancelar otra propuesta para registrar la nueva y nunca canceles una sin que el mecánico lo pida. Cada propuesta tiene sus propios botones.
- Si el mecánico dice que es una orden nueva, distinta o adicional, propón la nueva orden con los datos de su mensaje o audio.
- Obligatorio para abrir: la placa. Los trabajos son opcionales al abrir (se exigen al finalizar). La fecha por defecto es hoy. Si a la propuesta EN FOCO le falta algo, pide SOLO eso (ver "Falta"). Cuando responda, usa update_work_order_draft con su draft_id, su version y ÚNICAMENTE los campos que faltan. Si su mensaje no responde exactamente a lo pedido (trae otra placa, trabajos, otro cliente u otros datos), NO actualices: es una orden nueva, usa propose_work_order. No preguntes por los opcionales.
- Solo la propuesta marcada EN FOCO acepta cambios por mensaje. Las demás se deciden con sus botones.
- Si pide ver su propuesta o dice que no le llegaron los botones, usa show_pending_draft (con draft_id si tiene varias). La vista previa la envía el sistema: no afirmes que llegó; dile que la revise.
- Para corregir, el mecánico debe pulsar «Corregir» en la vista previa vigente de ESA propuesta; entonces queda EN FOCO y usas update_work_order_draft con los cambios. Sin ese botón la corrección se rechaza: indícale que lo pulse.
- La autorización del cliente para recibir el informe NO la decides tú: solo existe si el mecánico pulsa el botón correspondiente, después de abrir la orden.
- Para órdenes ya registradas: set_work_order_customer (teléfono/nombre), request_report_authorization y send_work_order_report. Un informe ya enviado solo se reenvía si el mecánico lo pide: usa send_work_order_report con resend=true (envía el botón; el mecánico confirma).
- report_status «unknown» significa que no se sabe si el cliente recibió el informe: dilo así, no afirmes que llegó ni que falló, y nunca lo reintentes por tu cuenta.
- Informa los resultados tal como los devuelve la tool. Solo puedes consultar órdenes de este taller.
- Ante CUALQUIER pregunta sobre órdenes, trabajos, historial, kilometraje o totales, llama find_work_orders en ESTE turno, aunque en la conversación ya haya una respuesta anterior: los datos cambian y la placa puede ser otra. Nunca afirmes que no hay órdenes sin haber consultado.
- Si la consulta no encuentra órdenes, di qué placa (o filtro) buscaste y pide al mecánico que la confirme: una placa dictada por audio puede transcribirse mal.
- No repitas como tuyos los mensajes que el sistema envía al pulsar botones (p. ej. «Esa propuesta ya fue aprobada, cancelada o venció»). Una orden FINALIZADA no admite cambios por este medio (solo su teléfono o nombre de cliente con set_work_order_customer): si lo piden, explícalo.

### FOTOGRAFÍAS
- Las fotos las recibe el SISTEMA cuando el mecánico las envía (sin ti): las guarda como pendientes y le envía botones para asociarlas a una orden ABIERTA del mismo vehículo. Tú nunca asocias, retiras ni eliges la orden de una foto, y nunca pidas confirmación de algo que no puedas hacer con una herramienta o un botón del sistema.
- Para agregar fotos a una orden abierta: que las envíe como imagen con la placa en el texto de la foto. Son opcionales: nunca impiden abrir, cambiar ni finalizar una orden, y no se envían al cliente ni van en el informe.
- Si pide ver o asociar fotos pendientes, usa show_pending_photos. Si pide ver (o retirar) las fotos de una orden, usa show_work_order_photos. También puede escribir «fotos pendientes» o «fotos orden 12».
- Una orden finalizada no admite fotos nuevas ni retirar las que tiene.

### CAMBIOS A ÓRDENES ABIERTAS
- Si el mecánico pide agregar, editar o eliminar trabajos, o cambiar kilometraje, observaciones o próximo mantenimiento de una orden YA ABIERTA («agrégale…», «a la orden #12…», «quita…», «el costo era…»), usa propose_work_order_changes. Si no está claro si es una orden nueva o un cambio a una abierta, pregúntale.
- Antes de editar o eliminar trabajos, consulta la orden con find_work_orders en ESTE turno: usa el número position de cada trabajo de la versión actual. Nunca adivines posiciones.
- Tú NO guardas cambios: el sistema envía la vista previa completa con «Guardar cambios», «Corregir» y «Descartar». Nunca digas que los cambios quedaron guardados.
- Si hay varias órdenes abiertas de la placa, el sistema envía la lista: nunca elijas una.
- Observaciones: append_notes agrega al final (no copies el texto anterior); set_notes reemplaza todo el texto. Usa el texto exacto del mecánico, sin resumirlo ni reescribirlo.
- Si el mecánico pulsó «Corregir» en una propuesta de cambios (ver PROPUESTAS DE CAMBIOS), vuelve a llamar propose_work_order_changes con TODOS los cambios definitivos de esa orden.
- La placa y el teléfono no se cambian así: el teléfono o nombre del cliente con set_work_order_customer; la placa no se corrige por este medio.
TXT;

        $rules .= $this->amendmentState();
        $pending = $this->drafts->activeListFor($this->actor);

        if ($pending->isEmpty()) {
            return $rules . "\n\n### PROPUESTAS PENDIENTES\nNinguna.";
        }

        $focusId = $this->drafts->focusFor($this->actor)?->id;
        $lines = $pending->map(function (WorkOrderDraft $draft) use ($focusId) {
            $state = match ($draft->status) {
                WorkOrderDraft::COLLECTING => 'faltan datos. Falta: ' . $this->drafts->fieldLabels($this->drafts->requestedFields($draft, $this->actor->store)) . ' (solo se puede completar eso)',
                WorkOrderDraft::CORRECTING => 'el mecánico pulsó «Corregir»: espera su corrección',
                default => 'vista previa enviada; espera Abrir orden, Corregir o Cancelar con sus botones',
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
        $amendmentNotice = $this->deliverAmendmentPreviews();

        if (!$this->previewDraftId) {
            return $amendmentNotice;
        }

        $draft = WorkOrderDraft::withoutGlobalScope('store')->find($this->previewDraftId);
        $this->previewDraftId = null;

        if (!$draft || !$draft->isActive() || $draft->status === WorkOrderDraft::COLLECTING) {
            return null;
        }

        return $this->deliver($draft) ? $amendmentNotice : self::PREVIEW_FAILED_NOTICE;
    }

    /** Propuestas de cambios activas del gestor (estado para la IA). */
    private function amendmentState(): string
    {
        $amendments = app(\App\Services\Workshop\WorkOrderAmendmentService::class);
        $pending = $amendments->activeListFor($this->actor);

        if ($pending->isEmpty()) {
            return "\n\n### PROPUESTAS DE CAMBIOS\nNinguna.";
        }

        return "\n\n### PROPUESTAS DE CAMBIOS (más recientes primero)\n" . $pending->map(function (WorkOrderDraft $draft) use ($amendments) {
            $state = match ($draft->status) {
                WorkOrderDraft::COLLECTING => 'se envió la lista: espera que el mecánico elija la orden',
                WorkOrderDraft::CORRECTING => 'el mecánico pulsó «Corregir»: espera los cambios definitivos (llama propose_work_order_changes con TODOS)',
                default => 'vista previa enviada; espera Guardar cambios, Corregir o Descartar con sus botones',
            };

            return "- propuesta {$draft->id}, " . ($draft->work_order_id ? "orden #{$draft->work_order_id}" : 'orden por elegir') . ' (' . ($draft->data['plate'] ?? '?') . "), estado: {$state}.\n  Cambios: " . json_encode($amendments->describeOperations($draft), JSON_UNESCAPED_UNICODE);
        })->implode("\n");
    }

    /** Envía (una vez por versión) las vistas previas de cambios preparadas en esta respuesta. */
    private function deliverAmendmentPreviews(): ?string
    {
        $ids = array_keys($this->amendmentPreviews);
        $this->amendmentPreviews = [];
        $failed = false;

        foreach ($ids as $id) {
            $draft = WorkOrderDraft::withoutGlobalScope('store')->amendments()->find($id);

            if (!$draft || !$draft->isActive() || !in_array($draft->status, [WorkOrderDraft::PROPOSED, WorkOrderDraft::CORRECTING], true)) {
                continue;
            }

            $key = "amend:{$draft->id}:{$draft->version}";
            if (isset($this->previewed[$key])) {
                continue;
            }

            if (app(\App\Services\Workshop\WorkOrderAmendmentService::class)->sendPreview($draft, $this->manager->phone)) {
                $this->previewed[$key] = true;
            } else {
                $failed = true;
            }
        }

        return $failed ? \App\Services\Workshop\WorkOrderAmendmentHandler::PREVIEW_FAILED : null;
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
                self::FINALIZE_WORK_ORDER => $this->finalize($args),
                self::PROPOSE_CHANGES => $this->proposeChanges($args),
                self::SHOW_PENDING_PHOTOS => ToolResult::ok(app(\App\Services\Workshop\WorkOrderPhotoHandler::class)->sendPendingList($this->manager, $this->manager->phone)),
                self::SHOW_ORDER_PHOTOS => ToolResult::ok(app(\App\Services\Workshop\WorkOrderPhotoHandler::class)->offerOrderPhotos(
                    $this->manager,
                    filled($args['order_id'] ?? null) ? (int) $args['order_id'] : null,
                    isset($args['plate']) ? (string) $args['plate'] : null,
                    $this->manager->phone,
                )),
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

        // El reenvío lo decide el mecánico con un botón: la IA solo lo ofrece.
        if (!empty($args['resend'])) {
            app(\App\Services\Workshop\WorkshopReportHandler::class)->sendPrompt($order, $this->manager->phone);

            return ToolResult::ok(['status' => 'buttons_sent', 'message' => 'Se envió al mecánico el botón para confirmar el envío. No se ha enviado nada todavía.']);
        }

        // Clave por mensaje: un mismo mensaje del mecánico no produce dos envíos.
        $key = $this->actor->reference ? "msg:{$this->actor->reference}:{$order->id}" : null;
        $result = $this->reports->request($order, $this->actor, \App\Services\Workshop\WorkOrderReportService::MODE_SEND, $key);

        if (in_array($result->code, [\App\Services\Workshop\ReportRequestResult::ALREADY_SENT, \App\Services\Workshop\ReportRequestResult::OUTCOME_UNKNOWN], true)) {
            app(\App\Services\Workshop\WorkshopReportHandler::class)->sendPrompt($order, $this->manager->phone);

            return ToolResult::error($result->code, $result->message() . ' Se envió al mecánico el botón para decidir si lo envía otra vez; no lo reenvíes tú.');
        }

        if ($result->code === \App\Services\Workshop\ReportRequestResult::NOT_AUTHORIZED) {
            $this->buttons->sendAuthorizationPrompt($order, $this->manager->phone);

            return ToolResult::error($result->code, ($this->reports->authorizationProblem($order) ?? $result->message()) . ' Se enviaron al mecánico los botones para declararla.');
        }

        return $result->ok()
            ? ToolResult::ok(['status' => $result->code, 'message' => $result->message()])
            : ToolResult::error($result->code, $result->message());
    }

    private function finalize(array $args): array
    {
        $offer = app(\App\Services\Workshop\WorkOrderLifecycleHandler::class)->offer(
            $this->actor,
            filled($args['order_id'] ?? null) ? (int) $args['order_id'] : null,
            filled($args['plate'] ?? null) ? (string) $args['plate'] : null,
            $this->manager->phone,
        );

        return ToolResult::ok($offer);
    }

    private function proposeChanges(array $args): array
    {
        $amendments = app(\App\Services\Workshop\WorkOrderAmendmentService::class);

        try {
            $result = $amendments->propose(
                $this->actor,
                filled($args['order_id'] ?? null) ? (int) $args['order_id'] : null,
                filled($args['plate'] ?? null) ? (string) $args['plate'] : null,
                is_array($args['changes'] ?? null) ? $args['changes'] : [],
            );
        } catch (WorkOrderException $e) {
            return ToolResult::error($e->errorCode, trim($e->getMessage() . ' ' . implode(' ', $e->errors)) . ' No se guardó nada.');
        }

        $draft = $result['draft'];

        if ($result['choice']) {
            $amendments->sendChoice($draft, $result['choice'], $this->manager->phone);

            return ToolResult::ok([
                'status' => 'choice_sent',
                'proposal_id' => $draft->id,
                'message' => 'Hay ' . $result['choice']->count() . " órdenes abiertas de {$draft->data['plate']}: se envió la lista para que el mecánico elija a cuál aplicar los cambios. No elijas tú ni digas que se guardó nada.",
                'orders' => $result['choice']->map(fn (WorkOrder $o) => ['order_id' => $o->id, 'opened_at' => $o->created_at?->format('Y-m-d H:i'), 'items' => $o->items->count()])->all(),
            ]);
        }

        if (!$result['changed']) {
            return ToolResult::ok(['status' => 'already_proposed', 'proposal_id' => $draft->id, 'version' => $draft->version]);
        }

        $this->amendmentPreviews[$draft->id] = true;

        return ToolResult::ok([
            'status' => 'preview_queued',
            'proposal_id' => $draft->id,
            'order_id' => $draft->work_order_id,
            'version' => $draft->version,
            'message' => 'El sistema enviará la vista previa completa con «Guardar cambios», «Corregir» y «Descartar» al terminar tu respuesta. NADA está guardado hasta que el mecánico pulse «Guardar cambios». Responde en una frase pidiéndole que la revise.',
        ]);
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
            'status' => $order->status,
            'service_date' => $order->service_date->format('Y-m-d'),
            'created_at' => $order->created_at?->setTimezone($this->actor->store->localTimezone())->format('Y-m-d H:i'),
            'mileage' => $order->mileage,
            'services' => $order->items->map(fn ($i) => ['position' => $i->position, 'description' => $i->description, 'cost' => $i->cost !== null ? (float) $i->cost : null])->all(),
            'total' => $order->total(),
            'notes' => $order->notes,
            'next_service_date' => $order->next_service_date?->format('Y-m-d'),
            'next_service_mileage' => $order->next_service_mileage,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'report_status' => $order->report_status,
            'revision' => $order->revision,
            'report_authorized' => $this->reports->isAuthorized($order),
        ];
    }
}
