<?php

namespace App\Services\Workshop;

use App\Models\WorkOrderReportDelivery;

/** Resultado de solicitar el envío del informe de una orden. */
final class ReportRequestResult
{
    public const QUEUED = 'queued';
    public const MISSING_PHONE = 'missing_phone';
    public const NOT_AUTHORIZED = 'not_authorized';
    public const ALREADY_SENT = 'already_sent';
    public const TEMPLATE_UNAVAILABLE = 'template_unavailable';
    public const IN_PROGRESS = 'in_progress';

    public const MESSAGES = [
        self::QUEUED => 'Informe en envío.',
        self::MISSING_PHONE => 'La orden no tiene teléfono del cliente.',
        self::NOT_AUTHORIZED => 'Falta que el taller confirme, con el botón o la acción del panel, que el cliente autorizó recibir el informe por WhatsApp en este número.',
        self::ALREADY_SENT => 'El informe de esta versión de la orden ya se envió a ese número.',
        self::TEMPLATE_UNAVAILABLE => 'No hay una plantilla de informe aprobada por Meta y el cliente no tiene una conversación abierta en las últimas 24 h.',
        self::IN_PROGRESS => 'Ya hay un envío del informe en curso para esta orden.',
    ];

    public function __construct(
        public readonly string $code,
        public readonly ?WorkOrderReportDelivery $delivery = null,
    ) {}

    public function ok(): bool
    {
        return $this->code === self::QUEUED;
    }

    public function message(): string
    {
        return self::MESSAGES[$this->code] ?? $this->code;
    }
}
