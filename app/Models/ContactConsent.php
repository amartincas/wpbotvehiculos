<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Evento de consentimiento (solo inserción). El estado vigente de un
 * propósito es su último registro; ver App\Services\Identity\ConsentService.
 */
class ContactConsent extends Model
{
    public const UPDATED_AT = null;

    /** Tratamiento de datos personales (registro del cliente en la plataforma). */
    public const PURPOSE_DATA_PROCESSING = 'data_processing';

    /** Comunicaciones OPERATIVAS: informes de trabajos realizados. */
    public const PURPOSE_WORK_NOTIFICATIONS = 'work_notifications';

    /** Comunicaciones COMERCIALES de la plataforma (invitación a registrarse/suscribirse). */
    public const PURPOSE_COMMERCIAL = 'commercial';

    public const PURPOSES = [
        self::PURPOSE_DATA_PROCESSING => 'Tratamiento de datos',
        self::PURPOSE_WORK_NOTIFICATIONS => 'Comunicaciones operativas (informes)',
        self::PURPOSE_COMMERCIAL => 'Comunicaciones comerciales',
    ];

    /** El propio contacto, por WhatsApp. */
    public const SOURCE_WHATSAPP = 'whatsapp';
    /** Registrado por un usuario de la plataforma en el panel. */
    public const SOURCE_PANEL = 'panel';

    // Las declaraciones de un taller ("el cliente autorizó el informe") NO
    // son consentimientos del cliente: se guardan en
    // work_order_report_authorizations.

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'granted' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Los registros de consentimiento no se modifican: registra uno nuevo.'));
        static::deleting(fn () => throw new \LogicException('Los registros de consentimiento no se eliminan.'));
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

}
