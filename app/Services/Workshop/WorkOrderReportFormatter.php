<?php

namespace App\Services\Workshop;

use App\Models\WhatsAppTemplate;
use App\Models\WorkOrder;

/**
 * Contenido del informe de una orden: texto completo (dentro de la ventana
 * de 24 h) o variables para la plantilla aprobada de la plataforma.
 *
 * Variables disponibles para parameters_map de la plantilla:
 * store_name, plate, vehicle, service_date, mileage, services, total,
 * notes, next_service, customer_name.
 */
class WorkOrderReportFormatter
{
    public const FIELDS = ['store_name', 'plate', 'vehicle', 'service_date', 'mileage', 'services', 'total', 'notes', 'next_service', 'customer_name'];

    public function text(WorkOrder $order): string
    {
        $f = $this->fields($order);

        $lines = [
            "🔧 *Informe de trabajo* — {$f['store_name']}",
            "Vehículo: {$f['plate']}" . ($f['vehicle'] !== '' ? " ({$f['vehicle']})" : ''),
            "Fecha: {$f['service_date']}",
        ];

        if ($f['mileage'] !== '') {
            $lines[] = "Kilometraje: {$f['mileage']}";
        }

        $lines[] = 'Trabajos realizados:';
        foreach ($order->items as $item) {
            $lines[] = '- ' . $item->description . ($item->cost !== null ? ': ' . $this->money((float) $item->cost) : '');
        }

        if ($f['total'] !== '') {
            $lines[] = "Total: {$f['total']}";
        }
        if ($f['notes'] !== '') {
            $lines[] = "Observaciones: {$f['notes']}";
        }
        if ($f['next_service'] !== '') {
            $lines[] = "Próximo mantenimiento: {$f['next_service']}";
        }

        return implode("\n", $lines);
    }

    /**
     * Valores ordenados para {{1}}, {{2}}… según parameters_map. Meta no
     * admite saltos de línea en las variables: todo va en una línea.
     *
     * @return list<string>
     */
    public function templateVariables(WhatsAppTemplate $template, WorkOrder $order): array
    {
        $fields = $this->fields($order);
        $map = $template->parameters_map ?? [];
        ksort($map);

        return array_values(array_map(
            fn ($key) => $this->singleLine($fields[$key] ?? '') ?: '-',
            $map,
        ));
    }

    /** @return array<string, string> */
    public function fields(WorkOrder $order): array
    {
        $order->loadMissing(['items', 'vehicle', 'store']);
        $total = $order->total();

        $next = array_filter([
            $order->next_service_date?->format('Y-m-d'),
            $order->next_service_mileage !== null ? number_format($order->next_service_mileage, 0, ',', '.') . ' km' : null,
        ]);

        return [
            'store_name' => (string) $order->store->name,
            'plate' => $order->vehicle->plate,
            'vehicle' => $order->vehicle->description(),
            'service_date' => $order->service_date->format('Y-m-d'),
            'mileage' => $order->mileage !== null ? number_format($order->mileage, 0, ',', '.') . ' km' : '',
            'services' => $order->items->map(fn ($item) => $item->description . ($item->cost !== null ? ' (' . $this->money((float) $item->cost) . ')' : ''))->implode('; '),
            'total' => $total !== null ? $this->money($total) : '',
            'notes' => (string) $order->notes,
            'next_service' => implode(' o ', $next),
            'customer_name' => (string) $order->customer_name,
        ];
    }

    private function money(float $value): string
    {
        return '$' . number_format($value, 0, ',', '.');
    }

    private function singleLine(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value));
    }
}
