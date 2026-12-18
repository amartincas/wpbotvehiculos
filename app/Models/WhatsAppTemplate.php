<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Plantilla de WhatsApp de la PLATAFORMA (número central, una WABA). La
 * administra el superadmin; store_id es un dato heredado sin uso.
 *
 * meta_status se registra manualmente: nada se asume aprobado por Meta y
 * solo las plantillas 'approved' se pueden enviar.
 */
class WhatsAppTemplate extends Model
{
    public const META_PENDING = 'pending';
    public const META_APPROVED = 'approved';
    public const META_REJECTED = 'rejected';
    public const META_PAUSED = 'paused';

    public const META_STATUSES = [
        self::META_PENDING => 'Pendiente / sin verificar',
        self::META_APPROVED => 'Aprobada',
        self::META_REJECTED => 'Rechazada',
        self::META_PAUSED => 'Pausada / deshabilitada',
    ];

    /** Usos automáticos. Una plantilla sin purpose solo se usa manualmente desde el chat. */
    public const PURPOSE_WORK_ORDER_REPORT = 'work_order_report';
    public const PURPOSE_COMMERCIAL_INVITATION = 'commercial_invitation';
    public const PURPOSE_REGISTRATION_APPROVED = 'registration_approved';
    public const PURPOSE_WORKSHOP_ACTIVATED = 'workshop_activated';
    public const PURPOSE_RECEIPT_REJECTED = 'payment_receipt_rejected';
    public const PURPOSE_MAINTENANCE_REMINDER = 'maintenance_reminder';

    /** purpose => categoría Meta obligatoria (operativa = utility, comercial = marketing). */
    public const PURPOSES = [
        self::PURPOSE_WORK_ORDER_REPORT => 'utility',
        self::PURPOSE_COMMERCIAL_INVITATION => 'marketing',
        self::PURPOSE_REGISTRATION_APPROVED => 'utility',
        self::PURPOSE_WORKSHOP_ACTIVATED => 'utility',
        self::PURPOSE_RECEIPT_REJECTED => 'utility',
        self::PURPOSE_MAINTENANCE_REMINDER => 'utility',
    ];

    public const PURPOSE_LABELS = [
        self::PURPOSE_WORK_ORDER_REPORT => 'Informe de orden de trabajo (operativa)',
        self::PURPOSE_COMMERCIAL_INVITATION => 'Invitación a registrarse / suscribirse (comercial)',
        self::PURPOSE_REGISTRATION_APPROVED => 'Registro de taller aprobado (operativa)',
        self::PURPOSE_WORKSHOP_ACTIVATED => 'Taller activado (operativa)',
        self::PURPOSE_RECEIPT_REJECTED => 'Comprobante de pago rechazado (operativa)',
        self::PURPOSE_MAINTENANCE_REMINDER => 'Recordatorio de mantenimiento al propietario (operativa)',
    ];

    protected $table = 'whatsapp_templates';

    protected $fillable = [
        'name',
        'body_preview',
        'parameters_map',
        'requires_phone_input',
        'language',
        'type',
        'meta_status',
        'purpose',
        'is_reengagement',
    ];

    protected $attributes = [
        'meta_status' => self::META_PENDING,
    ];

    protected $casts = [
        'parameters_map'  => 'array',
        'is_reengagement' => 'boolean',
        'requires_phone_input' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Lo operativo y lo comercial no se mezclan: la categoría Meta debe
        // corresponder al uso.
        static::saving(function (WhatsAppTemplate $template) {
            if ($template->purpose === null) {
                return;
            }

            $required = self::PURPOSES[$template->purpose]
                ?? throw new \InvalidArgumentException("Uso de plantilla desconocido: {$template->purpose}");

            if (($template->type ?? 'utility') !== $required) {
                throw new \InvalidArgumentException("Una plantilla para «{$template->purpose}» debe ser de categoría {$required}.");
            }
        });
    }

    /** Plantilla aprobada para un uso automático, o null si no hay. */
    public static function approvedFor(string $purpose): ?self
    {
        return static::approved()->where('purpose', $purpose)->latest('id')->first();
    }

    public function isCommercial(): bool
    {
        return $this->type === 'marketing';
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('meta_status', self::META_APPROVED);
    }

    public function isApproved(): bool
    {
        return $this->meta_status === self::META_APPROVED;
    }
}
