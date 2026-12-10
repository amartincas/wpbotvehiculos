<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Orden de trabajo de UN taller (procedencia) sobre un vehículo global. El
 * cliente es opcional: sin teléfono la orden se guarda igual y el informe
 * queda pendiente. Se crea y modifica solo mediante WorkOrderService.
 *
 * La orden no tiene "estado" propio: report_status es SOLO el estado del
 * informe. revision cuenta las correcciones (ver revisions).
 *
 * report_status resume el informe: pending (sin enviar), sending, sent,
 * failed. El detalle de cada intento está en reportDeliveries.
 */
class WorkOrder extends Model
{
    use BelongsToStore;

    public const SOURCE_WHATSAPP = 'whatsapp';
    public const SOURCE_PANEL = 'panel';

    public const REPORT_PENDING = 'pending';
    public const REPORT_SENDING = 'sending';
    public const REPORT_SENT = 'sent';
    public const REPORT_FAILED = 'failed';

    public const REPORT_STATUSES = [
        self::REPORT_PENDING => 'Pendiente',
        self::REPORT_SENDING => 'Enviando',
        self::REPORT_SENT => 'Enviado',
        self::REPORT_FAILED => 'Falló',
    ];

    protected $guarded = ['id'];

    protected $attributes = ['report_status' => self::REPORT_PENDING];

    protected function casts(): array
    {
        return [
            'service_date' => 'date',
            'next_service_date' => 'date',
            'mileage' => 'integer',
            'next_service_mileage' => 'integer',
            'revision' => 'integer',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'customer_contact_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(WorkOrderItem::class)->orderBy('position');
    }

    public function reportDeliveries(): HasMany
    {
        return $this->hasMany(WorkOrderReportDelivery::class)->latest('id');
    }

    /** Declaración vigente del taller para el teléfono actual (null = sin declarar). */
    public function reportAuthorization(): BelongsTo
    {
        return $this->belongsTo(WorkOrderReportAuthorization::class, 'report_authorization_id');
    }

    public function reportAuthorizations(): HasMany
    {
        return $this->hasMany(WorkOrderReportAuthorization::class)->latest('id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(WorkOrderRevision::class)->latest('revision');
    }

    public function createdByManager(): BelongsTo
    {
        return $this->belongsTo(StoreManager::class, 'created_by_store_manager_id');
    }

    public function total(): ?float
    {
        $costs = $this->items->pluck('cost')->filter(fn ($cost) => $cost !== null);

        return $costs->isEmpty() ? null : (float) $costs->sum();
    }
}
