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
    public const DUPLICATE_REQUEST = 'duplicate_request';
    public const NOT_SENT_YET = 'not_sent_yet';
    public const OUTCOME_UNKNOWN = 'outcome_unknown';
    public const RESEND_TOO_EARLY = 'resend_too_early';
    public const STALE_REVISION = 'stale_revision';
    public const ORDER_OPEN = 'order_open';

    public const MESSAGES = [
        self::QUEUED => 'Informe en envío.',
        self::MISSING_PHONE => 'La orden no tiene teléfono del cliente.',
        self::NOT_AUTHORIZED => 'Falta que el taller confirme, con el botón o la acción del panel, que el cliente autorizó recibir el informe por WhatsApp en este número.',
        self::ALREADY_SENT => 'El informe de esta versión de la orden ya se envió a ese número. Si quieres enviarlo otra vez, usa «Reenviar informe».',
        self::TEMPLATE_UNAVAILABLE => 'No hay una plantilla de informe aprobada por Meta y el cliente no tiene una conversación abierta en las últimas 24 h.',
        self::IN_PROGRESS => 'Ya hay un envío del informe en curso para esta orden.',
        self::DUPLICATE_REQUEST => 'Esa solicitud ya se registró; no se envió otra vez.',
        self::NOT_SENT_YET => 'Este informe todavía no se ha enviado: usa «Enviar informe».',
        self::OUTCOME_UNKNOWN => 'No sabemos si el cliente recibió el informe: Meta no confirmó el envío. Puede que ya lo tenga; no se reintenta automáticamente.',
        self::RESEND_TOO_EARLY => 'El resultado del último envío aún es desconocido. Espera unos minutos a la confirmación de Meta antes de enviarlo otra vez.',
        self::STALE_REVISION => 'La orden cambió desde que se mostró esa opción. Se ofrece el envío de la versión vigente.',
        self::ORDER_OPEN => 'La orden sigue abierta: el informe solo se envía cuando la orden esté finalizada.',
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
