<?php

namespace App\Services\Workshop;

use App\Models\Contact;
use App\Models\Store;
use App\Models\Vehicle;
use App\Models\VehicleOwner;
use App\Models\WorkOrder;
use App\Models\WorkOrderReportAuthorization;
use App\Models\WorkOrderRevision;
use App\Services\Identity\IdentityService;
use App\Support\Phone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Órdenes de trabajo de un taller. Toda validación y escritura pasa por aquí.
 *
 * - register() solo se invoca al APROBAR una propuesta (WorkOrderDraftService):
 *   la IA nunca crea órdenes definitivas. Aprobar ABRE la orden (status open,
 *   trabajos opcionales); finalize() la cierra de forma explícita.
 * - Una orden abierta la puede modificar y finalizar cualquier gestor activo
 *   y autorizado de su taller (assertOwnOrder es por taller). Una finalizada
 *   no admite modificaciones ordinarias (amend); el cliente (updateCustomer)
 *   y la corrección administrativa del panel (correct, solo el
 *   superadministrador) siguen permitidos.
 * - La autorización para el informe es una DECLARACIÓN del taller, hecha con
 *   una acción explícita (botón / acción del panel) y guardada aparte de los
 *   consentimientos del cliente.
 * - Las correcciones quedan en work_order_revisions y nunca envían informes.
 */
class WorkOrderService
{
    /** Campos de la orden que se pueden proponer o corregir. */
    public const FIELDS = ['plate', 'service_date', 'services', 'mileage', 'customer_phone', 'customer_name', 'brand', 'model', 'year', 'notes', 'next_service_date', 'next_service_mileage'];

    public function __construct(
        private readonly IdentityService $identity,
    ) {}

    /**
     * Normaliza y valida una propuesta SIN exigir los obligatorios: devuelve
     * qué falta (para pedir solo eso) y qué es inválido.
     *
     * @return array{data: array, missing: list<string>, errors: list<string>, invalid: list<string>}
     */
    public function inspect(Store $store, array $input): array
    {
        $input = array_intersect_key($input, array_flip(self::FIELDS));
        $input['services'] = array_values(array_filter(
            array_map(fn ($s) => is_array($s) ? ['description' => trim((string) ($s['description'] ?? '')), 'cost' => $s['cost'] ?? null] : null, (array) ($input['services'] ?? [])),
            fn ($s) => $s !== null && $s['description'] !== '',
        ));

        $missing = [];
        if (blank($input['plate'] ?? null)) {
            $missing[] = 'placa';
        }
        // Abrir la orden no exige trabajos: se exigen al finalizar.

        $today = $this->today($store);
        $input['service_date'] = filled($input['service_date'] ?? null) ? $input['service_date'] : $today;

        $validator = Validator::make($input, $this->rules($today, requireComplete: false), $this->messages());
        $data = $this->normalize($input);

        return [
            'data' => $data,
            'missing' => $missing,
            'errors' => $validator->errors()->all(),
            // Campos (primer nivel) con datos inválidos: services.0.cost → services.
            'invalid' => array_values(array_unique(array_map(fn ($key) => explode('.', $key)[0], $validator->errors()->keys()))),
        ];
    }

    /**
     * ABRE la orden (status open) a partir de datos aprobados; los trabajos
     * son opcionales. Idempotente por referencia (p. ej. "draft:{id}"),
     * también entre procesos: si otra solicitud ganó el índice único de
     * source_reference, devuelve esa orden. Con $declaration queda registrada
     * la declaración del taller; el envío lo solicita quien llama (y solo
     * procede cuando la orden esté finalizada).
     *
     * @throws WorkOrderException
     */
    public function register(WorkOrderActor $actor, array $input, ?ReportAuthorizationEvidence $declaration = null): WorkOrderResult
    {
        if ($actor->reference && ($existing = $this->findByReference($actor->reference))) {
            return $this->existingForReference($existing, $actor);
        }

        $data = $this->validateComplete($actor->store, $input, requireItems: false);

        try {
            $order = $this->createOpen($actor, $data, $declaration);
        } catch (UniqueConstraintViolationException $e) {
            // Carrera entre procesos con la misma referencia: gana una sola orden.
            $existing = $actor->reference ? $this->findByReference($actor->reference, locking: true) : null;

            if (!$existing) {
                throw $e;
            }

            return $this->existingForReference($existing, $actor);
        }

        // El informe se solicita aparte (tras confirmar la transacción de quien llama).
        return new WorkOrderResult($order->fresh(['items', 'vehicle']), true);
    }

    /**
     * Finalización explícita y transaccional. Exige al menos un trabajo y,
     * con $expectedRevision, que la orden no haya cambiado desde que se
     * mostró. Idempotente: una orden ya finalizada se devuelve sin cambios
     * (alreadyFinalized). No envía el informe ni toca su autorización.
     *
     * @throws WorkOrderException
     */
    public function finalize(WorkOrder $order, WorkOrderActor $actor, ?int $expectedRevision = null): FinalizeResult
    {
        $this->assertOwnOrder($order, $actor);

        return DB::transaction(function () use ($order, $actor, $expectedRevision) {
            $order = WorkOrder::withoutGlobalScope('store')->with(['items', 'vehicle'])->lockForUpdate()->findOrFail($order->id);

            if ($order->isFinalized()) {
                return new FinalizeResult($order, alreadyFinalized: true);
            }

            if ($expectedRevision !== null && $expectedRevision !== (int) $order->revision) {
                throw new WorkOrderException('stale_version', "La orden #{$order->id} cambió desde que se mostró: revisa la versión vigente antes de finalizar.");
            }

            if ($order->items->isEmpty()) {
                throw new WorkOrderException('no_items', "La orden #{$order->id} no tiene trabajos: agrega al menos uno antes de finalizarla.");
            }

            // Estado y fecha en la misma escritura (CHECK de M2b).
            $order->forceFill([
                'status' => WorkOrder::STATUS_FINALIZED,
                'finalized_at' => now(),
                ...$actor->attribution('finalized_by_store_manager_id', 'finalized_by_user_id'),
                'revision' => $order->revision + 1,
            ])->save();

            WorkOrderRevision::create([
                'work_order_id' => $order->id,
                'store_id' => $order->store_id,
                'revision' => $order->revision,
                ...$actor->attribution('changed_by_store_manager_id', 'changed_by_user_id'),
                'channel' => $actor->channel,
                'changes' => ['status' => ['from' => WorkOrder::STATUS_OPEN, 'to' => WorkOrder::STATUS_FINALIZED]],
            ]);

            WorkOrderReportService::syncReportStatus($order->id);

            return new FinalizeResult($order->fresh(['items', 'vehicle']), alreadyFinalized: false);
        });
    }

    /**
     * Modificación ordinaria de una orden ABIERTA (trabajos, kilometraje,
     * observaciones, próximo mantenimiento) por cualquier gestor del taller.
     * Protegida por revisión + huella: la orden debe seguir en
     * $expectedRevision y cada trabajo editado o retirado (y las
     * observaciones reemplazadas) debe coincidir con la huella de lo que se
     * mostró; si no, stale_version. No acepta placa ni cliente (el cliente
     * va por updateCustomer). Conserva la autorización del informe.
     *
     * Operaciones (las posiciones se refieren SIEMPRE a la versión mostrada,
     * no al resultado de operaciones anteriores del mismo lote):
     * - add_item{description, cost?}            al final, en orden;
     * - edit_item{position, expected, description?, cost?};
     * - remove_item{position, expected};
     * - set_mileage{mileage};
     * - set_notes{notes, expected}              reemplaza el texto completo;
     * - set_next_service{date?, mileage?}       solo las claves presentes.
     * expected = itemFingerprint() del trabajo o notesFingerprint() de las
     * observaciones vigentes.
     *
     * @throws WorkOrderException
     */
    public function amend(WorkOrder $order, WorkOrderActor $actor, int $expectedRevision, array $operations): WorkOrder
    {
        $this->assertOwnOrder($order, $actor);

        return DB::transaction(function () use ($order, $actor, $expectedRevision, $operations) {
            $order = WorkOrder::withoutGlobalScope('store')->with(['items', 'vehicle'])->lockForUpdate()->findOrFail($order->id);
            $this->assertOpen($order);

            if ($expectedRevision !== (int) $order->revision) {
                throw new WorkOrderException('stale_version', "La orden #{$order->id} cambió desde que se mostró: revisa la versión vigente.");
            }

            $data = $this->validateComplete($order->store, $this->amendedData($order, $operations), requireItems: false);

            return $this->applyChanges($order, $actor, $data, null);
        });
    }

    /**
     * Resultado que tendría amend() sobre la versión ACTUAL de la orden, sin
     * guardar nada (vista previa). Mismas validaciones que amend().
     *
     * @return array datos normalizados (formato currentData)
     *
     * @throws WorkOrderException
     */
    public function previewAmendment(WorkOrder $order, WorkOrderActor $actor, array $operations): array
    {
        $this->assertOwnOrder($order, $actor);
        $this->assertOpen($order);

        return $this->validateComplete($order->store, $this->amendedData($order, $operations), requireItems: false);
    }

    /** Huella de un trabajo tal como se mostró (descripción y costo). */
    public static function itemFingerprint(array $item): string
    {
        $cost = isset($item['cost']) && $item['cost'] !== null && $item['cost'] !== '' ? round((float) $item['cost'], 2) : null;

        return substr(hash('sha256', json_encode([trim((string) ($item['description'] ?? '')), $cost === null ? null : number_format($cost, 2, '.', '')])), 0, 16);
    }

    /** Huella del texto completo de las observaciones vigentes (null = sin observaciones). */
    public static function notesFingerprint(?string $notes): string
    {
        return substr(hash('sha256', (string) $notes), 0, 16);
    }

    /** Campos que amend() puede cambiar, en formato comparable (vista previa ↔ resultado guardado). */
    public static function amendableSnapshot(array $data): array
    {
        return [
            'services' => array_map(fn ($s) => [trim((string) $s['description']), isset($s['cost']) && $s['cost'] !== null ? number_format((float) $s['cost'], 2, '.', '') : null], array_values((array) ($data['services'] ?? []))),
            'mileage' => isset($data['mileage']) ? (int) $data['mileage'] : null,
            'notes' => $data['notes'] ?? null,
            'next_service_date' => $data['next_service_date'] ?? null,
            'next_service_mileage' => isset($data['next_service_mileage']) ? (int) $data['next_service_mileage'] : null,
        ];
    }

    /** @throws WorkOrderException si la orden ya está finalizada */
    public function assertOpen(WorkOrder $order): void
    {
        if (!$order->isOpen()) {
            throw new WorkOrderException('order_finalized', "La orden #{$order->id} está finalizada: no admite cambios.");
        }
    }

    private function existingForReference(WorkOrder $existing, WorkOrderActor $actor): WorkOrderResult
    {
        if ($existing->store_id !== $actor->store->id) {
            throw new WorkOrderException('duplicate_reference', 'Referencia ya usada.');
        }

        return new WorkOrderResult($existing, false);
    }

    /**
     * Aplica un lote de operaciones sobre la versión actual (ver amend()).
     *
     * @throws WorkOrderException
     */
    private function amendedData(WorkOrder $order, array $operations): array
    {
        $data = $this->currentData($order);
        $items = $data['services'];
        $invalid = fn (string $why) => new WorkOrderException('invalid_operation', $why);
        $stale = fn (string $what) => new WorkOrderException('stale_version', "{$what} de la orden #{$order->id} ya no es lo que se mostró: revisa la versión vigente.");
        $edited = $removed = $added = $seen = [];

        if ($operations === []) {
            throw $invalid('No se indicó ningún cambio.');
        }

        foreach ($operations as $operation) {
            $operation = (array) $operation;
            $op = $operation['op'] ?? null;

            if (in_array($op, ['edit_item', 'remove_item'], true)) {
                $position = filter_var($operation['position'] ?? null, FILTER_VALIDATE_INT);

                if ($position === false || !isset($items[$position - 1])) {
                    throw $invalid('No existe el trabajo ' . ($operation['position'] ?? '?') . ' en la versión vigente de la orden.');
                }
                if (isset($edited[$position]) || isset($removed[$position])) {
                    throw $invalid("El trabajo {$position} aparece en más de un cambio.");
                }
                if (!is_string($operation['expected'] ?? null) || !hash_equals(self::itemFingerprint($items[$position - 1]), $operation['expected'])) {
                    throw $stale("El trabajo {$position}");
                }
            } elseif (in_array($op, ['set_mileage', 'set_notes', 'set_next_service'], true)) {
                if (isset($seen[$op])) {
                    throw $invalid('Un mismo dato aparece en más de un cambio.');
                }
                $seen[$op] = true;
            }

            switch ($op) {
                case 'add_item':
                    $added[] = ['description' => $operation['description'] ?? '', 'cost' => $operation['cost'] ?? null];
                    break;
                case 'edit_item':
                    if (!array_key_exists('description', $operation) && !array_key_exists('cost', $operation)) {
                        throw $invalid("Indica qué cambia del trabajo {$position}.");
                    }
                    $edited[$position] = [
                        'description' => array_key_exists('description', $operation) ? $operation['description'] : $items[$position - 1]['description'],
                        'cost' => array_key_exists('cost', $operation) ? $operation['cost'] : $items[$position - 1]['cost'],
                    ];
                    break;
                case 'remove_item':
                    $removed[$position] = true;
                    break;
                case 'set_mileage':
                    $data['mileage'] = $operation['mileage'] ?? null;
                    break;
                case 'set_notes':
                    if (!is_string($operation['expected'] ?? null) || !hash_equals(self::notesFingerprint($data['notes']), $operation['expected'])) {
                        throw $stale('Las observaciones');
                    }
                    $data['notes'] = $operation['notes'] ?? null;
                    break;
                case 'set_next_service':
                    if (!array_key_exists('date', $operation) && !array_key_exists('mileage', $operation)) {
                        throw $invalid('Indica la fecha o el kilometraje del próximo mantenimiento.');
                    }
                    if (array_key_exists('date', $operation)) {
                        $data['next_service_date'] = $operation['date'];
                    }
                    if (array_key_exists('mileage', $operation)) {
                        $data['next_service_mileage'] = $operation['mileage'];
                    }
                    break;
                default:
                    throw $invalid('Operación no permitida sobre la orden (la placa y el cliente no se cambian aquí).');
            }
        }

        $services = [];
        foreach ($items as $index => $item) {
            if (!isset($removed[$index + 1])) {
                $services[] = $edited[$index + 1] ?? $item;
            }
        }

        $data['services'] = [...$services, ...$added];

        return $data;
    }

    private function createOpen(WorkOrderActor $actor, array $data, ?ReportAuthorizationEvidence $declaration): WorkOrder
    {
        return DB::transaction(function () use ($actor, $data, $declaration) {
            $vehicle = $this->vehicleFor($data);
            $contact = $data['customer_phone'] ? $this->identity->contactFor($data['customer_phone']) : null;

            $order = WorkOrder::create([
                'store_id' => $actor->store->id,
                'vehicle_id' => $vehicle->id,
                'customer_contact_id' => $contact?->id,
                'customer_phone' => $contact?->phone,
                'customer_name' => $data['customer_name'],
                'service_date' => $data['service_date'],
                'mileage' => $data['mileage'],
                'notes' => $data['notes'],
                'next_service_date' => $data['next_service_date'],
                'next_service_mileage' => $data['next_service_mileage'],
                'source' => $actor->channel,
                'source_reference' => $actor->reference,
                // Estado explícito: la columna no tiene valor por defecto (M2b).
                'status' => WorkOrder::STATUS_OPEN,
                'created_by_store_manager_id' => $actor->manager?->id,
                'created_by_user_id' => $actor->user?->id,
            ]);

            $this->replaceItems($order, $data['services']);

            if ($contact) {
                $this->declareOwnership($vehicle, $contact, $actor);

                if ($declaration) {
                    $this->recordDeclaration($order, $actor, $declaration);
                }
            }

            return $order;
        });
    }

    /**
     * Agrega o corrige el cliente (sin duplicar la orden). Un teléfono nuevo
     * anula la declaración anterior. Con $declaration se registra la
     * declaración para el teléfono resultante. No envía el informe.
     *
     * @throws WorkOrderException
     */
    public function updateCustomer(WorkOrder $order, WorkOrderActor $actor, array $input, ?ReportAuthorizationEvidence $declaration = null): WorkOrder
    {
        $this->assertOwnOrder($order, $actor);

        $validator = Validator::make($input, [
            'customer_phone' => ['required', 'string', $this->phoneRule()],
            'customer_name' => ['nullable', 'string', 'max:100'],
        ], ['customer_phone.required' => 'El teléfono del cliente es obligatorio.']);
        $this->throwIfInvalid($validator);

        $changes = ['customer_phone' => Phone::normalize($input['customer_phone'])];
        if (filled($input['customer_name'] ?? null)) {
            $changes['customer_name'] = trim($input['customer_name']);
        }

        return $this->applyChanges($order, $actor, $changes, $declaration);
    }

    /**
     * Corrección del panel (placa, fecha, trabajos, kilometraje, cliente,
     * observaciones, próximo mantenimiento). Registra la revisión; nunca
     * envía un informe ni cambia el estado de la orden. Sobre una orden
     * finalizada es la excepción administrativa EXCLUSIVA del superadministrador
     * (forbidden para cualquier otro actor; exige al menos un trabajo); sobre
     * una abierta rigen los permisos del panel y los trabajos son opcionales.
     *
     * @throws WorkOrderException
     */
    public function correct(WorkOrder $order, WorkOrderActor $actor, array $input, ?ReportAuthorizationEvidence $declaration = null): WorkOrder
    {
        $this->assertOwnOrder($order, $actor);

        return DB::transaction(function () use ($order, $actor, $input, $declaration) {
            // Estado leído con la orden bloqueada: si se finalizó después de
            // abrir el formulario, también rige la restricción.
            $order = WorkOrder::withoutGlobalScope('store')->with(['items', 'vehicle'])->lockForUpdate()->findOrFail($order->id);

            if ($order->isFinalized() && !$actor->isSuperAdmin()) {
                throw new WorkOrderException('forbidden', "La orden #{$order->id} está finalizada: solo el superadministrador puede corregirla.");
            }

            $data = $this->validateComplete($actor->store, $input + $this->currentData($order), requireItems: $order->isFinalized());

            return $this->applyChanges($order, $actor, $data, $declaration);
        });
    }

    /**
     * Declaración explícita del taller para el teléfono ACTUAL de la orden.
     *
     * @throws WorkOrderException
     */
    public function declareReportAuthorization(WorkOrder $order, WorkOrderActor $actor, ReportAuthorizationEvidence $evidence, ?string $expectedPhone = null): WorkOrder
    {
        $this->assertOwnOrder($order, $actor);

        return DB::transaction(function () use ($order, $actor, $evidence, $expectedPhone) {
            $order = WorkOrder::withoutGlobalScope('store')->lockForUpdate()->findOrFail($order->id);

            if (!$order->customer_phone) {
                throw new WorkOrderException('missing_phone', 'La orden no tiene teléfono del cliente.');
            }

            // La declaración se hizo para un número concreto: si cambió, no vale.
            if ($expectedPhone !== null && Phone::normalize($expectedPhone) !== $order->customer_phone) {
                throw new WorkOrderException('phone_changed', 'El teléfono del cliente cambió; confirma de nuevo la autorización.');
            }

            $this->recordDeclaration($order, $actor, $evidence);

            return $order->fresh();
        });
    }

    /** @throws WorkOrderException si la orden no es del taller del actor */
    public function assertOwnOrder(WorkOrder $order, WorkOrderActor $actor): void
    {
        if ($order->store_id !== $actor->store->id) {
            throw new WorkOrderException('not_found', 'Orden no encontrada.');
        }
    }

    /** Datos actuales de la orden en el formato de entrada. */
    public function currentData(WorkOrder $order): array
    {
        $order->loadMissing(['items', 'vehicle']);

        return [
            'plate' => $order->vehicle->plate,
            'service_date' => $order->service_date->format('Y-m-d'),
            'services' => $order->items->map(fn ($i) => ['description' => $i->description, 'cost' => $i->cost !== null ? (float) $i->cost : null])->all(),
            'mileage' => $order->mileage,
            'customer_phone' => $order->customer_phone,
            'customer_name' => $order->customer_name,
            'notes' => $order->notes,
            'next_service_date' => $order->next_service_date?->format('Y-m-d'),
            'next_service_mileage' => $order->next_service_mileage,
        ];
    }

    /** Aplica cambios con bloqueo, registra la revisión y gestiona la declaración. */
    private function applyChanges(WorkOrder $order, WorkOrderActor $actor, array $data, ?ReportAuthorizationEvidence $declaration): WorkOrder
    {
        return DB::transaction(function () use ($order, $actor, $data, $declaration) {
            $order = WorkOrder::withoutGlobalScope('store')->with(['items', 'vehicle'])->lockForUpdate()->findOrFail($order->id);
            $before = $this->currentData($order);
            $diff = [];

            foreach ($data as $field => $value) {
                if (!array_key_exists($field, $before) || in_array($field, ['brand', 'model', 'year'], true)) {
                    continue;
                }
                if ($this->comparable($field, $before[$field]) !== $this->comparable($field, $value)) {
                    $diff[$field] = ['from' => $before[$field], 'to' => $value];
                }
            }

            if ($diff !== []) {
                if (isset($diff['plate'])) {
                    $vehicle = $this->vehicleFor(['plate' => $data['plate'], 'brand' => null, 'model' => null, 'year' => null]);
                    $order->vehicle_id = $vehicle->id;
                }
                if (isset($diff['services'])) {
                    $this->replaceItems($order, $data['services']);
                }
                if (isset($diff['customer_phone'])) {
                    $contact = $data['customer_phone'] ? $this->identity->contactFor($data['customer_phone']) : null;
                    $order->customer_contact_id = $contact?->id;
                    $order->customer_phone = $contact?->phone;
                    // La declaración era para el número anterior.
                    $order->report_authorization_id = null;
                }

                foreach (['service_date', 'mileage', 'customer_name', 'notes', 'next_service_date', 'next_service_mileage'] as $field) {
                    if (isset($diff[$field])) {
                        $order->{$field} = $data[$field];
                    }
                }

                $order->revision++;
                $order->save();

                WorkOrderRevision::create([
                    'work_order_id' => $order->id,
                    'store_id' => $order->store_id,
                    'revision' => $order->revision,
                    ...$actor->attribution('changed_by_store_manager_id', 'changed_by_user_id'),
                    'channel' => $actor->channel,
                    'changes' => $diff,
                ]);

                // Nueva revisión (o destinatario): su informe queda pendiente
                // de envío; las entregas anteriores siguen como historial.
                WorkOrderReportService::syncReportStatus($order->id);

                if ($order->customer_contact_id && (isset($diff['customer_phone']) || isset($diff['plate']))) {
                    $this->declareOwnership($order->fresh()->vehicle, Contact::find($order->customer_contact_id), $actor);
                }
            }

            if ($declaration && $order->customer_phone && !$order->report_authorization_id) {
                $this->recordDeclaration($order, $actor, $declaration);
            }

            return $order->fresh(['items', 'vehicle']);
        });
    }

    private function recordDeclaration(WorkOrder $order, WorkOrderActor $actor, ReportAuthorizationEvidence $evidence): void
    {
        $authorization = WorkOrderReportAuthorization::create([
            'work_order_id' => $order->id,
            'store_id' => $order->store_id,
            'customer_phone' => $order->customer_phone,
            ...$actor->attribution('declared_by_store_manager_id', 'declared_by_user_id'),
            'channel' => $actor->channel,
            'evidence_type' => $evidence->type,
            'evidence_reference' => $evidence->reference,
            'statement' => WorkOrderReportAuthorization::STATEMENT,
            'declared_at' => now(),
        ]);

        $order->forceFill(['report_authorization_id' => $authorization->id])->save();
    }

    private function comparable(string $field, mixed $value): mixed
    {
        if ($field === 'services') {
            return array_map(fn ($s) => [trim((string) $s['description']), isset($s['cost']) && $s['cost'] !== null ? round((float) $s['cost'], 2) : null], array_values((array) $value));
        }

        return $value === null || $value === '' ? null : (string) $value;
    }

    private function replaceItems(WorkOrder $order, array $services): void
    {
        $order->items()->delete();

        foreach (array_values($services) as $i => $service) {
            $order->items()->create([
                'position' => $i + 1,
                'description' => trim($service['description']),
                'cost' => $service['cost'] ?? null,
            ]);
        }
    }

    /** @throws WorkOrderException */
    private function validateComplete(Store $store, array $input, bool $requireItems = true): array
    {
        $today = $this->today($store);
        $input = array_intersect_key($input, array_flip(self::FIELDS));
        $input['service_date'] = filled($input['service_date'] ?? null) ? $input['service_date'] : $today;
        $input['services'] = array_values(array_filter((array) ($input['services'] ?? []), 'is_array'));

        $rules = $this->rules($today, requireComplete: true);
        if (!$requireItems) {
            $rules['services'] = ['array', 'max:30'];
        }

        $this->throwIfInvalid(Validator::make($input, $rules, $this->messages()));

        return $this->normalize($input);
    }

    private function rules(string $today, bool $requireComplete): array
    {
        $plate = function ($attribute, $value, $fail) {
            if (!Vehicle::isValidPlate($value)) {
                $fail('La placa no es válida (5 a 8 letras o números).');
            }
        };

        return [
            'plate' => [$requireComplete ? 'required' : 'nullable', 'string', $plate],
            'service_date' => ['required', 'date_format:Y-m-d', "before_or_equal:{$today}"],
            'services' => $requireComplete ? ['required', 'array', 'min:1', 'max:30'] : ['array', 'max:30'],
            'services.*.description' => ['required', 'string', 'max:500'],
            'services.*.cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'mileage' => ['nullable', 'integer', 'min:0', 'max:3000000'],
            'customer_phone' => ['nullable', 'string', $this->phoneRule()],
            'customer_name' => ['nullable', 'string', 'max:100'],
            'brand' => ['nullable', 'string', 'max:50'],
            'model' => ['nullable', 'string', 'max:60'],
            'year' => ['nullable', 'integer', 'min:1900', 'max:' . (now()->year + 1)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'next_service_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:service_date'],
            'next_service_mileage' => ['nullable', 'integer', 'min:0', 'max:3000000'],
        ];
    }

    private function messages(): array
    {
        return [
            'plate.required' => 'La placa es obligatoria.',
            'services.required' => 'Indica al menos un trabajo realizado.',
            'services.min' => 'Indica al menos un trabajo realizado.',
            'services.*.description.required' => 'Cada trabajo necesita una descripción.',
            'service_date.before_or_equal' => 'La fecha del mantenimiento no puede ser futura.',
            'service_date.date_format' => 'La fecha debe tener el formato AAAA-MM-DD.',
            'mileage.*' => 'El kilometraje debe ser un número entero válido.',
            'services.*.cost.*' => 'El costo debe ser un número positivo.',
            'next_service_date.*' => 'La fecha del próximo mantenimiento no es válida (AAAA-MM-DD, posterior al servicio).',
            'year.*' => 'El año del vehículo no es válido.',
        ];
    }

    private function normalize(array $input): array
    {
        $blankToNull = fn ($v) => filled($v) ? (is_string($v) ? trim($v) : $v) : null;

        return [
            'plate' => filled($input['plate'] ?? null) ? Vehicle::normalizePlate($input['plate']) : null,
            'service_date' => $input['service_date'],
            'services' => array_values(array_map(fn ($s) => [
                'description' => trim((string) ($s['description'] ?? '')),
                'cost' => isset($s['cost']) && $s['cost'] !== '' && is_numeric($s['cost']) ? (float) $s['cost'] : null,
            ], (array) ($input['services'] ?? []))),
            'mileage' => isset($input['mileage']) && is_numeric($input['mileage']) ? (int) $input['mileage'] : null,
            'customer_phone' => filled($input['customer_phone'] ?? null) ? Phone::normalize($input['customer_phone']) : null,
            'customer_name' => $blankToNull($input['customer_name'] ?? null),
            'brand' => $blankToNull($input['brand'] ?? null),
            'model' => $blankToNull($input['model'] ?? null),
            'year' => isset($input['year']) && is_numeric($input['year']) ? (int) $input['year'] : null,
            'notes' => $blankToNull($input['notes'] ?? null),
            'next_service_date' => $blankToNull($input['next_service_date'] ?? null),
            'next_service_mileage' => isset($input['next_service_mileage']) && is_numeric($input['next_service_mileage']) ? (int) $input['next_service_mileage'] : null,
        ];
    }

    private function today(Store $store): string
    {
        return now()->setTimezone($store->localTimezone())->toDateString();
    }

    private function phoneRule(): \Closure
    {
        return function ($attribute, $value, $fail) {
            if (!Phone::isValid($value)) {
                $fail('El teléfono del cliente no es válido (incluye el código de país).');
            } elseif (Phone::platform() !== '' && Phone::normalize($value) === Phone::platform()) {
                $fail('Ese es el número de la plataforma, no el del cliente.');
            }
        };
    }

    private function throwIfInvalid(\Illuminate\Validation\Validator $validator): void
    {
        if ($validator->fails()) {
            throw new WorkOrderException('invalid_data', 'Datos incompletos o inválidos.', $validator->errors()->all());
        }
    }

    /** Vehículo global por placa; solo se completan datos vacíos. */
    private function vehicleFor(array $data): Vehicle
    {
        $vehicle = Vehicle::createOrFirst(['plate' => $data['plate']], array_filter([
            'brand' => $data['brand'] ?? null,
            'model' => $data['model'] ?? null,
            'year' => $data['year'] ?? null,
        ], fn ($value) => $value !== null));

        foreach (['brand', 'model', 'year'] as $field) {
            if ($vehicle->{$field} === null && ($data[$field] ?? null) !== null) {
                $vehicle->{$field} = $data[$field];
            }
        }

        if ($vehicle->isDirty()) {
            $vehicle->save();
        }

        return $vehicle;
    }

    /** Propiedad declarada: un cambio cierra el periodo vigente (no se sobrescribe). */
    private function declareOwnership(Vehicle $vehicle, Contact $contact, WorkOrderActor $actor): void
    {
        $current = VehicleOwner::where('vehicle_id', $vehicle->id)->current()->lockForUpdate()->get();

        if ($current->contains('contact_id', $contact->id)) {
            return;
        }

        VehicleOwner::whereKey($current->pluck('id'))->update(['ended_at' => now()]);

        VehicleOwner::create([
            'vehicle_id' => $vehicle->id,
            'contact_id' => $contact->id,
            'declared_by_store_id' => $actor->store->id,
            'source' => VehicleOwner::SOURCE_WORKSHOP_DECLARED,
            'started_at' => now(),
        ]);
    }

    private function findByReference(string $reference, bool $locking = false): ?WorkOrder
    {
        return WorkOrder::withoutGlobalScope('store')
            ->where('source_reference', $reference)
            ->when($locking, fn ($q) => $q->sharedLock())
            ->first();
    }
}
