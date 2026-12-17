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
 * (datos pedidos, «Corregir» o la única propuesta con vista previa; ver
 * WorkOrderDraftService::focusFor).
 *
 * Cambios a una orden ABIERTA: propose_work_order_changes solo prepara la
 * propuesta (WorkOrderAmendmentService); el backend resuelve la orden (lista
 * si hay varias abiertas de la placa), envía la vista previa completa y
 * guarda únicamente cuando el mecánico pulsa «Guardar cambios».
 */
class WorkshopTools implements AgentTools, DeliversOwnReply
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
    public const ASSOCIATE_PENDING_PHOTOS = 'associate_pending_photos';

    private readonly WorkOrderActor $actor;

    /** Borrador creado en ESTA respuesta (un mensaje = una sola propuesta). */
    private ?WorkOrderDraft $runDraft = null;

    /** Borrador cuya vista previa se envía al terminar la respuesta. */
    private ?int $previewDraftId = null;

    /** Propuestas de cambios cuya vista previa se envía al terminar la respuesta. */
    private array $amendmentPreviews = [];

    /** Versiones ya entregadas en esta respuesta ("id:versión"): sin duplicados. */
    private array $previewed = [];

    /**
     * En ESTA respuesta el sistema ya entregó al mecánico el mensaje que
     * responde a la acción (vista previa, botones, lista o fotos): el texto
     * de la IA no se envía (DeliversOwnReply), para no duplicar respuestas.
     */
    private bool $ownReply = false;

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
            ToolResult::fn(self::UPDATE_DRAFT, 'Cambia la propuesta EN FOCO (draft_id y version vigentes, ver PROPUESTAS PENDIENTES). Solo la propuesta EN FOCO: si el sistema le pidió datos faltantes, si el mecánico pulsó «Corregir» en ella o, si es su ÚNICA propuesta pendiente con vista previa, cuando el mensaje es una corrección INEQUÍVOCA de ella. Envía solo los campos que cambian; services reemplaza la lista completa de trabajos. El sistema envía la vista previa nueva (versión nueva); nada se abre sin su botón.', [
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
            ToolResult::fn(self::ASSOCIATE_PENDING_PHOTOS, 'Cuando el mecánico ya envió fotos y pide asociarlas a una orden, o dice de qué placa son («relaciona estas fotos a HSZ039»), indica la placa: el sistema busca SUS fotos pendientes (las ya recibidas; no hace falta reenviarlas) y le envía la confirmación con botones (una orden abierta: confirmar; varias: elegir). NO asocia nada: solo el botón del mecánico asocia.', [
                'type' => 'object',
                'properties' => ['plate' => ['type' => 'string', 'description' => 'Placa que dijo el mecánico.']],
                'required' => ['plate'],
            ]),
            ToolResult::fn(self::SHOW_ORDER_PHOTOS, 'Reenvía al mecánico las fotos asociadas a una orden (y, si la orden está abierta, la opción de retirar alguna). Si indica una placa con varias órdenes con fotos, el sistema envía la lista para que elija: nunca elijas tú.', [
                'type' => 'object',
                'properties' => [
                    'order_id' => ['type' => 'integer', 'description' => 'Número de orden, si el mecánico lo dijo.'],
                    'plate' => ['type' => 'string', 'description' => 'Placa, si no dijo el número de orden.'],
                ],
            ]),
            ToolResult::fn(self::FIND_WORK_ORDERS, 'Consulta órdenes registradas por ESTE taller (más recientes primero por fecha de servicio). ALCANCE: sin plate ni order_id consulta TODO el taller; así se responden las preguntas generales («¿qué órdenes tenemos abiertas?», «¿cuántas hay pendientes?», «¿qué se atendió hoy?»), aunque antes se haya hablado de un vehículo: nunca heredes una placa anterior en ellas. El resultado trae scope, el alcance realmente aplicado («Todo el taller», «Vehículo ABC123» u «Orden #N»): comunícalo en tu respuesta. Los filtros son opcionales y se aplican todos juntos. Devuelve una página de órdenes y, calculado sobre TODAS las coincidencias: count, total_sum (suma de los costos conocidos), total_is_partial, orders_without_cost, orders_with_partial_cost, has_more y next_offset; con placa, también last_mileage. Para contar o sumar usa count y total_sum, nunca sumes tú. total_sum null significa que no hay costos registrados, NO que el total sea $0. Si total_is_partial es true, el total NO es la facturación completa: dilo. Si has_more es true hay más órdenes: pide la siguiente página con offset=next_offset. last_mileage es el último kilometraje de todo el historial del vehículo en este taller, sin importar los demás filtros. «Atendidas» = date_basis service_date; «registradas» = created_at.', [
                'type' => 'object',
                'properties' => [
                    'plate' => ['type' => 'string', 'description' => 'Placa del vehículo. Envíala SOLO si el mecánico pide un vehículo concreto («¿y HSZ039?») o se refiere inequívocamente a uno ya mencionado («esa», «ese carro»). En una pregunta general, nunca la tomes de mensajes anteriores ni de una propuesta pendiente.'],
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
- Cada mensaje que describe trabajos realizados es una orden NUEVA (salvo que pida agregarlos o cambiarlos en una orden YA ABIERTA —ver CAMBIOS A ÓRDENES ABIERTAS— o que corrija inequívocamente la propuesta EN FOCO): usa propose_work_order aunque haya propuestas pendientes, incluso de la misma placa. Nunca lo mezcles con una pendiente, nunca pidas cancelar otra propuesta para registrar la nueva y nunca canceles una sin que el mecánico lo pida. Cada propuesta tiene sus propios botones.
- Si el mecánico dice que es una orden nueva, distinta o adicional, propón la nueva orden con los datos de su mensaje o audio.
- Obligatorio para abrir: la placa. Los trabajos son opcionales al abrir (se exigen al finalizar). La fecha por defecto es hoy. Si a la propuesta EN FOCO le falta algo, pide SOLO eso (ver "Falta"). Cuando responda, usa update_work_order_draft con su draft_id, su version y ÚNICAMENTE los campos que faltan (si falta el teléfono del cliente, puede acompañarlo su nombre). Si su mensaje no responde exactamente a lo pedido (trae otra placa, trabajos u otros datos), NO actualices: es una orden nueva, usa propose_work_order. No preguntes por los opcionales.
- Solo la propuesta marcada EN FOCO acepta cambios por mensaje. Las demás se deciden con sus botones.
- Corrección por mensaje de la propuesta EN FOCO con vista previa: si el mecánico corrige INEQUÍVOCAMENTE esa propuesta («no, eran 40 mil», «quítale la alineación», «la placa es HSZ093», «agrégale el cambio de aceite»), usa update_work_order_draft con su draft_id, su version y solo lo que cambia (services: la lista completa). No hace falta que pulse «Corregir». Si describe trabajos de un vehículo sin referirse a la propuesta, es una orden nueva (propose_work_order). Si no está claro si corrige la propuesta o es otra orden, pregúntale antes de llamar cualquier herramienta.
- Si pide ver su propuesta o dice que no le llegaron los botones, usa show_pending_draft (con draft_id si tiene varias). La vista previa la envía el sistema: no afirmes que llegó.
- Si ninguna propuesta está EN FOCO (varias pendientes), una corrección por mensaje no se puede aplicar: pregunta a cuál se refiere y pídele pulsar «Corregir» en ESA vista previa; entonces queda EN FOCO y usas update_work_order_draft.
- La autorización del cliente para recibir el informe NO la decides tú: solo existe si el mecánico pulsa el botón correspondiente, después de abrir la orden.
- Para órdenes ya registradas: set_work_order_customer (teléfono/nombre), request_report_authorization y send_work_order_report. Un informe ya enviado solo se reenvía si el mecánico lo pide: usa send_work_order_report con resend=true (envía el botón; el mecánico confirma).
- report_status «unknown» significa que no se sabe si el cliente recibió el informe: dilo así, no afirmes que llegó ni que falló, y nunca lo reintentes por tu cuenta.
- Solo puedes consultar órdenes de este taller.
- Ante CUALQUIER pregunta sobre órdenes, trabajos, historial, kilometraje o totales, llama find_work_orders en ESTE turno, aunque en la conversación ya haya una respuesta anterior: los datos cambian. Nunca afirmes que no hay órdenes sin haber consultado.
- Alcance de la consulta: una pregunta GENERAL («¿qué órdenes tenemos abiertas?», «¿cuántas hay pendientes?», «¿qué se atendió hoy?») es de TODO el taller: llama find_work_orders SIN plate ni order_id, aunque antes se haya hablado de un vehículo o haya propuestas pendientes de alguna placa. Usa plate solo si el mecánico pide un vehículo concreto o se refiere inequívocamente a uno ya mencionado («esa», «ese carro»).
- Al responder una consulta, indica su alcance con el valor de scope, tal cual («Todo el taller», «Vehículo ABC123» u «Orden #N»).
- Si la consulta no encuentra órdenes y buscaste por placa (scope «Vehículo …»), di qué placa (o filtro) buscaste y pide al mecánico que la confirme: una placa dictada por audio puede transcribirse mal. Si buscaste por número de orden (scope «Orden #N»), di que esa orden no se encontró en el taller. Si la consulta era de todo el taller, di que no hay órdenes en el taller con esos filtros y no pidas confirmar ninguna placa.
- No repitas como tuyos los mensajes que el sistema envía al pulsar botones. Una orden FINALIZADA no admite cambios por este medio (solo su teléfono o nombre de cliente con set_work_order_customer): si lo piden, explícalo.

### NOMBRES Y RESULTADOS
- Una propuesta (draft_id) se llama «Propuesta #X» y todavía NO es una orden. Al pulsar «Abrir orden» pasa a ser la «Orden #Y» (order_id); en find_work_orders, proposal_id indica de qué propuesta vino. Nunca uses el número de una propuesta como número de orden ni al revés.
- Cuando un resultado trae status, message, next_steps y refs (draft_id = Propuesta #, work_order_id = Orden #), comunica el message (salvo que traiga reply_rule: ya se envió) y ofrece SOLO esos next_steps. agent_note es una indicación para ti: no la muestres. Si la herramienta devuelve un error, explica error.message y no digas que se hizo. Nunca inventes estados, trabajos ni pasos siguientes.
- En consultas nombra el estado de cada orden con status_label y el del informe con report_status_label, tal cual; los trabajos son solo los de services, y los pasos posibles solo los de next_steps.

### FOTOGRAFÍAS
- Las fotos las recibe el SISTEMA cuando el mecánico las envía (sin ti): las guarda como pendientes y le envía botones para asociarlas a una orden ABIERTA del mismo vehículo. Tú nunca asocias, retiras ni eliges la orden de una foto, ni afirmes que una foto quedó asociada, retirada o enviada (lo confirma el sistema cuando el mecánico pulsa sus botones), y nunca pidas confirmación de algo que no puedas hacer con una herramienta o un botón del sistema.
- Para agregar fotos NUEVAS a una orden abierta: que las envíe como imagen con la placa en el texto de la foto. Son opcionales: nunca impiden abrir, cambiar ni finalizar una orden, y no se envían al cliente ni van en el informe.
- Las fotos ya enviadas quedan guardadas como pendientes: NUNCA pidas reenviarlas. Si pide asociarlas o dice de qué placa son, usa associate_pending_photos con esa placa. Si pide ver o asociar fotos pendientes sin decir la placa, usa show_pending_photos. Si pide ver (o retirar) las fotos de una orden, usa show_work_order_photos. También puede escribir «fotos pendientes» o «fotos orden 12».
- Una orden finalizada no admite fotos nuevas ni retirar las que tiene.

### RESPUESTAS DEL SISTEMA
- Si una herramienta devuelve reply_rule, el sistema ya respondió esa acción con su propio mensaje: no lo repitas ni lo confirmes. Si el mecánico preguntó además otra cosa en el mismo mensaje, empieza tu texto con [RESPUESTA APARTE] y responde solo esa pregunta; sin esa marca tu texto no se envía.

### CAMBIOS A ÓRDENES ABIERTAS
- Si el mecánico pide agregar, editar o eliminar trabajos, o cambiar kilometraje, observaciones o próximo mantenimiento de una orden YA ABIERTA («agrégale…», «a la orden #12…», «quita…», «el costo era…»), usa propose_work_order_changes. Si no está claro si es una orden nueva o un cambio a una abierta, pregúntale.
- Antes de editar o eliminar trabajos, consulta la orden con find_work_orders en ESTE turno: usa el número position de cada trabajo de la versión actual. Nunca adivines posiciones.
- Tú NO guardas cambios: el sistema envía la vista previa completa con «Guardar cambios», «Corregir» y «Descartar». Nunca digas que los cambios quedaron guardados.
- Si hay varias órdenes abiertas de la placa, el sistema envía la lista: nunca elijas una.
- Si pide agregar trabajos y no hay orden abierta (el error trae details.new_order_offer), confirma que recibiste esos trabajos, di que no hay orden abierta de esa placa y OFRECE preparar una propuesta de orden nueva con ellos. Solo si acepta, usa propose_work_order con esa placa y esos trabajos. Nunca digas que se agregaron ni que se abrió una orden.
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
                default => 'vista previa enviada; espera Abrir orden, Corregir o Cancelar con sus botones' . ($draft->id === $focusId ? '; acepta correcciones inequívocas por mensaje' : ''),
            };

            return "- Propuesta #{$draft->id}: draft_id={$draft->id}, version={$draft->version}" . ($draft->id === $focusId ? ' [EN FOCO]' : '')
                . ", estado: {$state}.\n  Datos: " . json_encode($draft->data, JSON_UNESCAPED_UNICODE);
        });

        return $rules . "\n\n### PROPUESTAS PENDIENTES (más recientes primero)\n" . $lines->implode("\n")
            . ($focusId ? '' : "\nNinguna está EN FOCO.");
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

    public function deliveredOwnReply(): bool
    {
        return $this->ownReply;
    }

    /**
     * Marca con la que la IA indica que su texto responde OTRA pregunta del
     * mismo mensaje (no la acción, que ya respondió el sistema).
     */
    public const SEPARATE_ANSWER = '[RESPUESTA APARTE]';

    private const REPLY_RULE = 'El sistema ya envió (o enviará al terminar tu respuesta) el mensaje de esta acción: NO lo repitas, resumas ni confirmes. Si en el mismo mensaje el mecánico preguntó ADEMÁS otra cosa distinta de esta acción, empieza tu texto con ' . self::SEPARATE_ANSWER . ' y responde SOLO esa pregunta. Sin esa marca tu texto no se envía.';

    /**
     * Cuando el sistema ya entregó la respuesta de la acción, el texto de la
     * IA solo se envía si responde otra pregunta (marcado con
     * SEPARATE_ANSWER). Devuelve ese texto sin la marca, o null.
     */
    public function separateAnswer(string $text): ?string
    {
        $text = trim($text);

        if (!str_starts_with($text, self::SEPARATE_ANSWER)) {
            return null;
        }

        $answer = trim(substr($text, strlen(self::SEPARATE_ANSWER)));

        return $answer !== '' ? $answer : null;
    }

    /** La acción en curso ya entrega (o entregará al terminar) su propio mensaje. */
    private function deliversReply(): bool
    {
        return $this->ownReply || $this->previewDraftId !== null || $this->amendmentPreviews !== [];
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
                $this->ownReply = true;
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
            $this->ownReply = true;
        }

        return $sent;
    }

    public function execute(string $name, string $argumentsJson): array
    {
        $args = ToolResult::decode($argumentsJson);

        if ($args === null) {
            return ToolResult::error('invalid_arguments', 'Argumentos inválidos.');
        }

        $delivering = $this->deliversReply();

        try {
            $result = match ($name) {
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
                self::SHOW_PENDING_PHOTOS, self::SHOW_ORDER_PHOTOS, self::ASSOCIATE_PENDING_PHOTOS => $this->photos($name, $args),
                default => ToolResult::error('unknown_tool', "Tool desconocida: {$name}"),
            };
        } catch (WorkOrderException $e) {
            $result = ToolResult::fromException($e);
        }

        // Esta llamada hizo que el sistema responda la acción: la IA no la repite.
        if (!$delivering && $this->deliversReply()) {
            $result['reply_rule'] = self::REPLY_RULE;
        }

        return $result;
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
            return $this->outcome('already_proposed', "La {$this->drafts->proposalLabel($proposal->draft)} de este mensaje ya está preparada (versión {$proposal->draft->version}); no se creó otra.", $this->proposalSteps($proposal->draft), $proposal->draft->id, extra: ['draft_id' => $proposal->draft->id, 'version' => $proposal->draft->version]);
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
        $draft = $proposal->draft;
        $label = $this->drafts->proposalLabel($draft);

        if (!$proposal->isComplete()) {
            $requested = $this->drafts->fieldLabels($this->drafts->requestedFields($draft, $this->actor->store));

            return $this->outcome('incomplete', "A la {$label} le falta: {$requested}. No se registró nada.", ["Enviar: {$requested}", 'Pulsar «Cancelar» si es otra orden'], $draft->id, extra: [
                'draft_id' => $draft->id,
                'version' => $draft->version,
                'missing' => $proposal->missing,
                'errors' => $proposal->errors,
                'agent_note' => 'Pide solo lo que falta o corrige lo inválido.',
            ]);
        }

        $this->previewDraftId = $draft->id;

        return $this->outcome('preview_queued', "Vista previa de la {$label} (versión {$draft->version}) enviada. Todavía NO es una orden: se abre solo al pulsar «" . array_values($this->drafts->buttons($draft))[0] . '».', $this->proposalSteps($draft), $draft->id, extra: [
            'draft_id' => $draft->id,
            'version' => $draft->version,
            'agent_note' => 'El sistema enviará al mecánico la vista previa completa (con el total) y sus botones al terminar tu respuesta: esa vista previa ES la respuesta a esta acción (ver reply_rule). Si la vista previa no llega, el sistema avisa.',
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

        $label = $this->drafts->proposalLabel($draft);

        if ($draft->status === WorkOrderDraft::COLLECTING) {
            $missing = $this->drafts->fieldLabels($this->drafts->requestedFields($draft, $this->actor->store));

            return $this->outcome('missing_data_shown', "Se reenvió la {$label}: le falta {$missing}.", ["Enviar: {$missing}", 'Pulsar «Cancelar» si es otra orden'], $draft->id, extra: ['draft_id' => $draft->id, 'version' => $draft->version, 'missing' => $missing]);
        }

        return $this->outcome('preview_resent', "Se reenvió la vista previa vigente de la {$label} (versión {$draft->version}).", $this->proposalSteps($draft), $draft->id, extra: ['draft_id' => $draft->id, 'version' => $draft->version]);
    }

    private function discard(array $args): array
    {
        $pending = $this->chosenDraft($args);

        if (is_array($pending)) {
            return $pending;
        }

        $this->drafts->reject($pending, null, $this->actor);

        return $this->outcome('discarded', "{$this->drafts->proposalLabel($pending)} cancelada. No se registró ninguna orden. Las demás propuestas pendientes siguen igual.", [], $pending->id, extra: ['draft_id' => $pending->id]);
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

        $summary = $this->summary($order);

        return $this->outcome('customer_updated', "Cliente de la {$this->drafts->orderLabel($order)} actualizado. El informe NO se envió."
            . ($authorized ? '' : ' Se enviaron los botones para declarar si el cliente autorizó recibirlo; sin esa declaración no se envía.'), $summary['next_steps'], orderId: $order->id, extra: [
                'order' => $summary,
                'report_authorized' => $authorized,
            ]);
    }

    private function requestAuthorization(array $args): array
    {
        $order = $this->queries->order($this->actor->store, (int) ($args['order_id'] ?? 0));

        if (!$order->customer_phone) {
            return ToolResult::error('missing_phone', 'La orden no tiene teléfono del cliente.');
        }

        if (!$this->buttons->sendAuthorizationPrompt($order, $this->manager->phone)) {
            return ToolResult::error('delivery_failed', 'WhatsApp no entregó los botones. No se registró nada; pide al mecánico que lo intente de nuevo en unos minutos.');
        }

        $this->ownReply = true;

        return $this->outcome('buttons_sent', "Se enviaron los botones para declarar si el cliente autorizó recibir el informe de la {$this->drafts->orderLabel($order)}.", ['Pulsar «Autorizó el envío» o «No enviar»'], orderId: $order->id);
    }

    private function sendReport(array $args): array
    {
        $order = $this->queries->order($this->actor->store, (int) ($args['order_id'] ?? 0));

        // El reenvío lo decide el mecánico con un botón: la IA solo lo ofrece.
        if (!empty($args['resend'])) {
            $this->ownReply = app(\App\Services\Workshop\WorkshopReportHandler::class)->sendPrompt($order, $this->manager->phone) || $this->ownReply;

            return ToolResult::ok(['status' => 'buttons_sent', 'message' => 'Se envió al mecánico el botón para confirmar el envío. No se ha enviado nada todavía.']);
        }

        // Clave por mensaje: un mismo mensaje del mecánico no produce dos envíos.
        $key = $this->actor->reference ? "msg:{$this->actor->reference}:{$order->id}" : null;
        $result = $this->reports->request($order, $this->actor, \App\Services\Workshop\WorkOrderReportService::MODE_SEND, $key);

        // El mensaje del sistema (estado del informe + botón) es la respuesta.
        if (in_array($result->code, [\App\Services\Workshop\ReportRequestResult::ALREADY_SENT, \App\Services\Workshop\ReportRequestResult::OUTCOME_UNKNOWN], true)) {
            if (!app(\App\Services\Workshop\WorkshopReportHandler::class)->sendPrompt($order, $this->manager->phone)) {
                return ToolResult::error($result->code, $result->message() . ' WhatsApp no entregó el botón para decidir si se envía otra vez: explícalo al mecánico. No lo reenvíes tú.');
            }

            $this->ownReply = true;

            return ToolResult::error($result->code, $result->message() . ' Se envió al mecánico ese estado con el botón para decidir si lo envía otra vez; no lo reenvíes tú.');
        }

        if ($result->code === \App\Services\Workshop\ReportRequestResult::NOT_AUTHORIZED) {
            $problem = $this->reports->authorizationProblem($order) ?? $result->message();

            // Solo la falta de declaración se resuelve con los botones (no
            // la falta de teléfono ni que el cliente haya revocado): en esos
            // casos la IA explica el motivo y el paso siguiente.
            if ($problem !== \App\Services\Workshop\WorkOrderReportService::MISSING_DECLARATION) {
                return ToolResult::error($result->code, $problem . ' No se envió el informe.' . ($order->customer_phone ? '' : ' Para agregar el teléfono usa set_work_order_customer.'));
            }

            if (!$this->buttons->sendAuthorizationPrompt($order, $this->manager->phone, 'No se envió el informe: falta declarar si el cliente autorizó recibirlo.')) {
                return ToolResult::error($result->code, $problem . ' No se envió el informe y WhatsApp no entregó los botones para declararla: pide al mecánico que lo intente de nuevo en unos minutos.');
            }

            $this->ownReply = true;

            return ToolResult::error($result->code, $problem . ' No se envió el informe. Se enviaron al mecánico ese motivo y los botones para declararla.');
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

        // El sistema ya envió el resumen con «Finalizar» o la lista para elegir.
        $this->ownReply = true;
        $orderId = $offer['order_id'] ?? null;

        return $this->outcome($offer['status'], $offer['message'], $offer['status'] === 'choice_sent'
            ? ['Elegir en la lista la orden que se finaliza']
            : ['Pulsar «Finalizar» para finalizar la orden', 'Pulsar «Seguir editando» para dejarla abierta'], orderId: $orderId, extra: array_diff_key($offer, array_flip(['status', 'message'])));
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
            return $this->newOrderOffer($e, $args)
                ?? ToolResult::error($e->errorCode, trim($e->getMessage() . ' ' . implode(' ', $e->errors)) . ' No se guardó nada.');
        }

        $draft = $result['draft'];

        if ($result['choice']) {
            $amendments->sendChoice($draft, $result['choice'], $this->manager->phone);
            $this->ownReply = true;

            return $this->outcome('choice_sent', 'Hay ' . $result['choice']->count() . " órdenes abiertas de {$draft->data['plate']}: se envió la lista para elegir a cuál aplicar los cambios. No se guardó nada.", ['Elegir en la lista la orden a la que se aplican los cambios'], extra: [
                'proposal_id' => $draft->id,
                'orders' => $result['choice']->map(fn (WorkOrder $o) => ['order_id' => $o->id, 'opened_at' => $o->created_at?->format('Y-m-d H:i'), 'items' => $o->items->count()])->all(),
                'agent_note' => 'No elijas tú ni digas que se guardó nada.',
            ]);
        }

        if (!$result['changed']) {
            return $this->outcome('already_proposed', "Esos cambios a la Orden #{$draft->work_order_id} ya están en su vista previa; no se creó otra.", self::AMENDMENT_STEPS, orderId: $draft->work_order_id, extra: ['proposal_id' => $draft->id, 'version' => $draft->version]);
        }

        $this->amendmentPreviews[$draft->id] = true;

        return $this->outcome('preview_queued', "Vista previa de los cambios a la Orden #{$draft->work_order_id} enviada. NADA está guardado hasta pulsar «Guardar cambios».", self::AMENDMENT_STEPS, orderId: $draft->work_order_id, extra: [
            'proposal_id' => $draft->id,
            'order_id' => $draft->work_order_id,
            'version' => $draft->version,
            'agent_note' => 'El sistema enviará la vista previa completa al terminar tu respuesta: esa vista previa ES la respuesta a esta acción (ver reply_rule).',
        ]);
    }

    /**
     * Trabajos para agregar sin orden abierta donde incorporarlos (ninguna
     * abierta de la placa, o la orden indicada ya está finalizada): no se
     * guarda nada; la IA confirma que los recibió y OFRECE preparar una
     * propuesta de orden nueva con ellos (propose_work_order solo si acepta;
     * la orden se sigue abriendo con su botón). Null si no aplica.
     */
    private function newOrderOffer(WorkOrderException $e, array $args): ?array
    {
        if (!in_array($e->errorCode, ['no_open_order', 'order_finalized'], true)) {
            return null;
        }

        $services = collect(is_array($args['changes'] ?? null) ? $args['changes'] : [])
            ->filter(fn ($c) => is_array($c) && ($c['op'] ?? null) === 'add_item' && filled($c['description'] ?? null))
            ->map(fn (array $c) => ['description' => trim((string) $c['description']), 'cost' => is_numeric($c['cost'] ?? null) ? (float) $c['cost'] : null])
            ->values()
            ->all();

        if ($services === []) {
            return null;
        }

        $plate = $e->errorCode === 'order_finalized'
            ? $this->queries->order($this->actor->store, (int) $args['order_id'])->vehicle->plate
            : Vehicle::normalizePlate((string) ($args['plate'] ?? ''));

        return ToolResult::error($e->errorCode, $e->getMessage() . " No se guardó nada. Dile al mecánico que recibiste los trabajos (enuméralos con su costo, si lo dijo), que no hay una orden abierta de {$plate} donde agregarlos, y pregúntale si quiere que prepare una propuesta de orden NUEVA con esos trabajos. No llames propose_work_order hasta que acepte; si acepta, llámala con esa placa y esos trabajos (el sistema enviará la vista previa y la orden solo se abre con su botón).", [
            'new_order_offer' => ['plate' => $plate, 'services' => $services],
        ]);
    }

    /**
     * Fotos: el sistema envía la lista, las fotos o la propuesta de
     * asociación con botones (esa es la respuesta). Nunca asocia.
     *
     * @throws WorkOrderException
     */
    private function photos(string $name, array $args): array
    {
        $handler = app(\App\Services\Workshop\WorkOrderPhotoHandler::class);
        $plate = isset($args['plate']) ? (string) $args['plate'] : null;

        $result = match ($name) {
            self::SHOW_PENDING_PHOTOS => $handler->sendPendingList($this->manager, $this->manager->phone),
            self::SHOW_ORDER_PHOTOS => $handler->offerOrderPhotos($this->manager, filled($args['order_id'] ?? null) ? (int) $args['order_id'] : null, $plate, $this->manager->phone),
            default => $handler->offerPendingForPlate($this->manager, (string) $plate, $this->manager->phone),
        };

        $this->ownReply = true;

        return ToolResult::ok($result);
    }

    private function find(array $args): array
    {
        $result = $this->queries->search($this->actor->store, $args);
        $result['orders'] = $result['orders']->map(fn (WorkOrder $o) => $this->summary($o))->all();
        // H-16: alcance REAL, según los filtros que el backend aplicó.
        $result['scope'] = match (true) {
            isset($result['filters']['order_id']) => "Orden #{$result['filters']['order_id']}",
            isset($result['filters']['plate']) => "Vehículo {$result['filters']['plate']}",
            default => 'Todo el taller',
        };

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
            'label' => "Orden #{$order->id}",
            // Propuesta que la abrió (si vino de una): «Propuesta #X» → «Orden #Y».
            'proposal_id' => str_starts_with((string) $order->source_reference, 'draft:') ? (int) substr($order->source_reference, 6) : null,
            'plate' => $order->vehicle->plate,
            'status' => $order->status,
            'status_label' => WorkOrder::STATUSES[$order->status] ?? $order->status,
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
            'report_status_label' => WorkOrder::REPORT_STATUSES[$order->report_status] ?? $order->report_status,
            'revision' => $order->revision,
            'report_authorized' => $this->reports->isAuthorized($order),
            'next_steps' => $this->orderSteps($order),
        ];
    }

    /**
     * Siguientes pasos REALES de una orden según su estado (H-11), calculados
     * por el backend; la IA no los inventa.
     *
     * @return list<string>
     */
    private function orderSteps(WorkOrder $order): array
    {
        $problem = $this->reports->authorizationProblem($order);
        $authStep = match (true) {
            !$order->customer_phone => 'Agregar el teléfono del cliente para poder enviarle el informe',
            $problem === \App\Services\Workshop\WorkOrderReportService::MISSING_DECLARATION => 'Declarar si el cliente autorizó recibir el informe',
            $problem !== null => "No se puede enviar el informe: {$problem}",
            default => null,
        };

        if ($order->isOpen()) {
            return array_values(array_filter([
                'Agregar o cambiar trabajos, kilometraje u observaciones',
                $order->items->isEmpty() ? 'Agregar al menos un trabajo antes de finalizarla' : 'Finalizarla cuando termine la intervención',
                $authStep,
                'El informe solo se envía cuando la orden esté finalizada',
            ]));
        }

        if ($authStep !== null) {
            return [$authStep, 'Una orden finalizada no admite cambios de trabajos'];
        }

        return [
            match ($order->report_status) {
                WorkOrder::REPORT_SENT => 'Informe enviado: reenviarlo solo si el mecánico lo pide',
                WorkOrder::REPORT_SENDING => 'Informe en envío: esperar la confirmación',
                WorkOrder::REPORT_UNKNOWN => 'No se sabe si el cliente recibió el informe: reenviarlo solo si el mecánico lo decide',
                default => 'Enviar el informe al cliente',
            },
            'Una orden finalizada no admite cambios de trabajos',
        ];
    }

    /** Pasos de una propuesta de apertura según su estado y sus botones reales. */
    private function proposalSteps(WorkOrderDraft $draft): array
    {
        $open = array_values($this->drafts->buttons($draft))[0];

        return [
            "Pulsar «{$open}» para abrir la orden",
            $this->drafts->focusFor($this->actor)?->id === $draft->id ? 'Escribir la corrección o pulsar «Corregir»' : 'Pulsar «Corregir» para cambiarla',
            'Pulsar «Cancelar» si no corresponde',
        ];
    }

    private const AMENDMENT_STEPS = ['Pulsar «Guardar cambios» para guardarlos', 'Pulsar «Corregir» para cambiarlos', 'Pulsar «Descartar» si no corresponden'];

    /**
     * Resultado normalizado de una operación conversacional (H-13):
     * status, message (redactado por el backend, listo para el mecánico),
     * next_steps (acciones disponibles, decididas por el backend) y refs
     * (draft_id = Propuesta #, work_order_id = Orden #). Se omiten los vacíos.
     */
    private function outcome(string $status, string $message, array $nextSteps = [], ?int $draftId = null, ?int $orderId = null, array $extra = []): array
    {
        return ToolResult::ok(array_filter([
            'status' => $status,
            'message' => $message,
            'next_steps' => $nextSteps,
            'refs' => array_filter(['draft_id' => $draftId, 'work_order_id' => $orderId]),
        ], fn ($v) => $v !== [] && $v !== null) + $extra);
    }
}
