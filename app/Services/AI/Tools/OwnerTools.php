<?php

namespace App\Services\AI\Tools;

use App\Models\Contact;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Services\Workshop\OwnerHistoryService;

/**
 * Tools del propietario REGISTRADO (contexto owner): solo lectura de las
 * órdenes en las que fue cliente. El contacto lo fija el sistema.
 */
class OwnerTools implements AgentTools
{
    public const LIST_MY_VEHICLES = 'list_my_vehicles';
    public const GET_MY_HISTORY = 'get_my_vehicle_history';

    public function __construct(
        private readonly Contact $owner,
        private readonly OwnerHistoryService $history,
    ) {}

    public function definitions(): array
    {
        return [
            ToolResult::fn(self::LIST_MY_VEHICLES, 'Lista los vehículos del propietario que tienen trabajos registrados a su nombre.', [
                'type' => 'object', 'properties' => new \stdClass(),
            ]),
            ToolResult::fn(self::GET_MY_HISTORY, 'Historial de trabajos del propietario (todos los talleres), opcionalmente de una placa.', [
                'type' => 'object',
                'properties' => ['plate' => ['type' => 'string']],
            ]),
        ];
    }

    public function instructions(): string
    {
        return <<<'TXT'
### HISTORIAL (propietario registrado)
- Para consultar vehículos o trabajos usa SIEMPRE las tools; responde solo con lo que devuelven. No inventes trabajos, fechas ni costos.
- Indica el taller que realizó cada trabajo.
- Usa status_label: una orden «Abierta» es una intervención en curso; no presentes sus trabajos como terminados.
TXT;
    }

    public function finish(): ?string
    {
        return null;
    }

    public function execute(string $name, string $argumentsJson): array
    {
        $args = ToolResult::decode($argumentsJson) ?? [];

        return match ($name) {
            self::LIST_MY_VEHICLES => ToolResult::ok(['vehicles' => $this->history->vehicles($this->owner)
                ->map(fn (Vehicle $v) => ['plate' => $v->plate, 'vehicle' => $v->description()])->all()]),
            self::GET_MY_HISTORY => ToolResult::ok(['orders' => $this->history->history($this->owner, filled($args['plate'] ?? null) ? (string) $args['plate'] : null)
                ->map(fn (WorkOrder $o) => [
                    'plate' => $o->vehicle->plate,
                    'workshop' => $o->store->name,
                    // Abierta = intervención en curso (no terminada); Finalizada = terminada.
                    'status_label' => WorkOrder::STATUSES[$o->status] ?? $o->status,
                    'service_date' => $o->service_date->format('Y-m-d'),
                    'mileage' => $o->mileage,
                    'services' => $o->items->map(fn ($i) => ['description' => $i->description, 'cost' => $i->cost !== null ? (float) $i->cost : null])->all(),
                    'total' => $o->total(),
                    'notes' => $o->notes,
                    'next_service_date' => $o->next_service_date?->format('Y-m-d'),
                    'next_service_mileage' => $o->next_service_mileage,
                ])->all()]),
            default => ToolResult::error('unknown_tool', "Tool desconocida: {$name}"),
        };
    }
}
