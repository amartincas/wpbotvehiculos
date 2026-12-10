<?php

namespace App\Services\Workshop;

use App\Models\WorkOrderReportAuthorization;

/**
 * Evidencia de la acción EXPLÍCITA con la que el taller declara la
 * autorización del cliente: el botón de WhatsApp pulsado (WAMID de la
 * respuesta) o la acción del panel. Nunca la crea la IA.
 */
final class ReportAuthorizationEvidence
{
    private function __construct(
        public readonly string $type,
        public readonly ?string $reference,
    ) {}

    public static function whatsappButton(?string $wamid, string $buttonId): self
    {
        return new self(WorkOrderReportAuthorization::EVIDENCE_WHATSAPP_BUTTON, mb_substr(trim(($wamid ?? '-') . ' ' . $buttonId), 0, 191));
    }

    public static function panelAction(string $reference): self
    {
        return new self(WorkOrderReportAuthorization::EVIDENCE_PANEL_ACTION, mb_substr($reference, 0, 191));
    }
}
