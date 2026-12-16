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
 * Ciclo de vida (status), independiente del informe:
 * - open: se abre al iniciar la intervención (puede no tener trabajos); se
 *   modifica mientras tanto.
 * - finalized: acción explícita de un gestor (exige al menos un trabajo).
 *   No admite modificaciones ordinarias y solo entonces se envía el informe.
 * No hay cierre automático ni reapertura. Toda orden nueva debe indicar su
 * estado explícitamente (no hay valor por defecto, ver booted()).
 * revision cuenta los cambios (ver revisions).
 *
 * report_status resume el informe de la REVISIÓN VIGENTE al destinatario
 * vigente (WorkOrderReportService::syncReportStatus): sent si alguna entrega
 * se confirmó; si no, sending (en curso), unknown (resultado desconocido),
 * failed o pending. El historial de cada intento está en reportDeliveries.
 */
class WorkOrder extends Model
{
    use BelongsToStore;

    public const SOURCE_WHATSAPP = 'whatsapp';
    public const SOURCE_PANEL = 'panel';

    public const STATUS_OPEN = 'open';
    public const STATUS_FINALIZED = 'finalized';

    public const STATUSES = [
        self::STATUS_OPEN => 'Abierta',
        self::STATUS_FINALIZED => 'Finalizada',
    ];

    public const REPORT_PENDING = 'pending';
    public const REPORT_SENDING = 'sending';
    public const REPORT_SENT = 'sent';
    public const REPORT_FAILED = 'failed';
    public const REPORT_UNKNOWN = 'unknown';

    public const REPORT_STATUSES = [
        self::REPORT_PENDING => 'Pendiente',
        self::REPORT_SENDING => 'Enviando',
        self::REPORT_SENT => 'Enviado',
        self::REPORT_FAILED => 'Falló',
        self::REPORT_UNKNOWN => 'Resultado desconocido',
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
            'finalized_at' => 'datetime',
        ];
    }

    /**
     * Mismas reglas que los CHECK de MariaDB (M2b), también en SQLite: estado
     * explícito y válido, y finalized_at presente solo si está finalizada.
     */
    protected static function booted(): void
    {
        static::saving(function (WorkOrder $order) {
            if (!array_key_exists($order->status, self::STATUSES)) {
                throw new \LogicException('Una orden de trabajo debe indicar su estado explícitamente (open o finalized).');
            }

            if (($order->status === self::STATUS_FINALIZED) !== ($order->finalized_at !== null)) {
                throw new \LogicException('finalized_at debe existir si y solo si la orden está finalizada.');
            }
        });
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function isFinalized(): bool
    {
        return $this->status === self::STATUS_FINALIZED;
    }

    public function scopeOpen(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->where('status', self::STATUS_OPEN);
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

    public function finalizedByManager(): BelongsTo
    {
        return $this->belongsTo(StoreManager::class, 'finalized_by_store_manager_id');
    }

    public function total(): ?float
    {
        $costs = $this->items->pluck('cost')->filter(fn ($cost) => $cost !== null);

        return $costs->isEmpty() ? null : (float) $costs->sum();
    }
}
