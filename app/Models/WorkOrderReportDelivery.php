<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un intento de envío del informe de una orden: destinatario, canal (texto
 * en ventana de 24 h o plantilla aprobada), estado y resultado.
 */
class WorkOrderReportDelivery extends Model
{
    use BelongsToStore;

    public const QUEUED = 'queued';
    public const SENT = 'sent';
    public const DELIVERED = 'delivered';
    public const READ = 'read';
    public const FAILED = 'failed';

    /** Estados que cuentan como "ya enviado o en curso" (no se duplica). */
    public const ACTIVE_STATUSES = [self::QUEUED, self::SENT, self::DELIVERED, self::READ];

    public const CHANNEL_TEXT = 'text';
    public const CHANNEL_TEMPLATE = 'template';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['attempted_at' => 'datetime'];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }
}
