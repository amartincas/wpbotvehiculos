<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * DECLARACIÓN DEL TALLER (no consentimiento del cliente): el mecánico o el
 * usuario del taller afirma, mediante una acción explícita (botón de
 * WhatsApp o acción del panel), que el cliente autorizó recibir el informe
 * de ESTA orden en ESTE número. La evidencia es la acción del declarante,
 * no una manifestación del propietario. Solo inserción.
 */
class WorkOrderReportAuthorization extends Model
{
    public const UPDATED_AT = null;

    public const EVIDENCE_WHATSAPP_BUTTON = 'whatsapp_button';
    public const EVIDENCE_PANEL_ACTION = 'panel_action';

    public const STATEMENT = 'El taller declara que el cliente autorizó el tratamiento de sus datos para este servicio y recibir el informe de esta orden de trabajo por WhatsApp en este número.';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['declared_at' => 'datetime', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Las declaraciones no se modifican: registra una nueva.'));
        static::deleting(fn () => throw new \LogicException('Las declaraciones no se eliminan.'));
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }
}
