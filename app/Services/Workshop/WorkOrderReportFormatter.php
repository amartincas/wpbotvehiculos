<?php

namespace App\Services\Workshop;

use App\Models\WhatsAppTemplate;
use App\Models\WorkOrder;

/**
 * Contenido del informe de una orden: texto completo (dentro de la ventana
 * de 24 h) o variables para la plantilla aprobada de la plataforma.
 *
 * Plantilla de la plataforma (purpose work_order_report): TEMPLATE_BODY con
 * TEMPLATE_MAP. Usa solo datos que toda orden tiene (taller, placa, fecha y
 * al menos un trabajo); marca, modelo, año, kilometraje, costos,
 * observaciones y próximo mantenimiento son opcionales y no se exigen.
 *
 * Variables disponibles para parameters_map de la plantilla:
 * store_name, plate, vehicle, service_date, mileage, services (solo las
 * descripciones de los trabajos), services_detail (trabajos con su costo),
 * total, notes, next_service, customer_name. Los opcionales vacíos se
 * envían como «-».
 */
class WorkOrderReportFormatter
{
    public const FIELDS = ['store_name', 'plate', 'vehicle', 'service_date', 'mileage', 'services', 'services_detail', 'total', 'notes', 'next_service', 'customer_name'];

    /** Cuerpo aprobado en Meta (referencia para body_preview; Meta no recibe este texto). */
    public const TEMPLATE_BODY = "Hola, te compartimos el informe de la orden de trabajo realizada al vehiculo con placas {{1}} en nuestro taller {{2}}.\n\nFecha: {{3}}\nTrabajos realizados: {{4}}\n\nGracias por confiar en nosotros.";

    /** parameters_map de esa plantilla: {{N}} => campo. */
    public const TEMPLATE_MAP = ['1' => 'plate', '2' => 'store_name', '3' => 'service_date', '4' => 'services'];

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

    /**
     * Instantánea del envío, armada UNA sola vez al solicitarlo:
     * - body: cuerpo HTTP exacto para Meta, serializado aquí y nunca más
     *   (el job lo envía byte a byte; el hash cubre estos bytes);
     * - text: lo que lee el cliente; en plantilla es una REPRESENTACIÓN con
     *   el cuerpo aprobado y los parámetros (Meta compone el texto final).
     *
     * @return array{body: string, sha256: string, text: string, message_type: string, template_name: ?string, template_language: ?string}
     */
    public function snapshot(WorkOrder $order, string $recipient, ?WhatsAppTemplate $template, string $callbackData): array
    {
        $payload = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $recipient];

        if ($template) {
            $variables = $this->templateVariables($template, $order);
            $definition = ['name' => $template->name, 'language' => ['code' => $template->language]];

            // Un components vacío es un error de validación en Meta.
            if ($variables !== []) {
                $definition['components'] = [[
                    'type' => 'body',
                    'parameters' => array_map(fn ($value) => ['type' => 'text', 'text' => (string) $value], $variables),
                ]];
            }

            $payload += ['type' => 'template', 'template' => $definition];
            $text = $this->templateRepresentation($template, $variables, $order);
        } else {
            $text = $this->text($order);
            $payload += ['type' => 'text', 'text' => ['body' => $text]];
        }

        $payload['biz_opaque_callback_data'] = $callbackData;
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return [
            'body' => $body,
            'sha256' => hash('sha256', $body),
            'text' => $text,
            'message_type' => $template ? 'template' : 'text',
            'template_name' => $template?->name,
            'template_language' => $template?->language,
        ];
    }

    /** Cuerpo aprobado con los parámetros ({{N}}); sin cuerpo registrado, el texto completo. */
    private function templateRepresentation(WhatsAppTemplate $template, array $variables, WorkOrder $order): string
    {
        $body = (string) ($template->body_preview ?? '');

        if ($body === '') {
            return $this->text($order);
        }

        return preg_replace_callback('/\{\{(\d+)\}\}/', fn ($m) => $variables[(int) $m[1] - 1] ?? $m[0], $body);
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
            'services' => $order->items->map(fn ($item) => $item->description)->implode('; '),
            'services_detail' => $order->items->map(fn ($item) => $item->description . ($item->cost !== null ? ' (' . $this->money((float) $item->cost) . ')' : ''))->implode('; '),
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
