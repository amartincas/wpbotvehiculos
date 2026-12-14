<?php

namespace App\Models;

use App\Services\Admin\AuditedWrite;
use App\Services\Admin\ProtectedWriteException;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'city',
    'description',
    'address',
    'public_phone',
    'timezone',
    'personality_type',
    'system_prompt',
    'status',
])]
// wa_*: columnas heredadas (un número por store). El número es central
// (PlatformSettings::whatsapp()); se conservan sin uso hasta la limpieza física.
#[Hidden(['wa_access_token'])]
class Store extends Model
{
    use HasFactory;

    /**
     * Estados operativos (panel y personal por WhatsApp). La vigencia
     * comercial es aparte: ver hasActiveSubscription() / canOperateWorkshop().
     */
    public const OPERATIONAL_STATUSES = ['active', 'demo'];

    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';
    public const STATUS_DEMO = 'demo';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_ACTIVE, self::STATUS_INACTIVE, self::STATUS_DEMO];

    public const REVIEW_APPROVED = 'approved';
    public const REVIEW_REJECTED = 'rejected';

    /** Solo cambian dentro de StoreAdminService (AuditedWrite) y quedan auditados. */
    public const PROTECTED_FIELDS = ['status', 'review_decision', 'reviewed_at', 'reviewed_by_user_id'];

    /**
     * Un store nuevo nace inactivo hasta que el superadmin lo active
     * (el registro público no debe dar acceso inmediato a la operación).
     */
    protected $attributes = [
        'status' => self::STATUS_INACTIVE,
        'timezone' => self::DEFAULT_TIMEZONE,
    ];

    public const DEFAULT_TIMEZONE = 'America/Bogota';

    protected function casts(): array
    {
        return [
            'personality_type' => 'string',
            'wa_access_token' => 'encrypted',
            'wa_connected_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Store $store) {
            if ($store->isDirty(self::PROTECTED_FIELDS) && ! AuditedWrite::allows(AuditedWrite::STORE)) {
                throw new ProtectedWriteException('El estado y la revisión del taller se cambian solo mediante StoreAdminService.');
            }
        });
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /** Personal del taller (mecánicos/encargados), por número personal de WhatsApp. */
    public function managers(): HasMany
    {
        return $this->hasMany(StoreManager::class);
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, StoreManager> */
    public function activeManagers()
    {
        return $this->managers()
            ->where('is_active', true)
            ->when(Phone::platform() !== '', fn ($q) => $q->where('phone', '!=', Phone::platform()))
            ->get();
    }

    /**
     * Encargado activo de ESTE store con ese teléfono. El número central
     * nunca cuenta como encargado.
     */
    public function findManager(?string $phone): ?StoreManager
    {
        $phone = Phone::normalize($phone);

        if ($phone === '' || $phone === Phone::platform()) {
            return null;
        }

        return $this->managers()->where('is_active', true)->where('phone', $phone)->first();
    }

    /** Timezone del store, o la de por defecto si la guardada no es válida. */
    public function localTimezone(): string
    {
        return in_array($this->timezone, timezone_identifiers_list(), true)
            ? $this->timezone
            : self::DEFAULT_TIMEZONE;
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isDemo(): bool
    {
        return $this->status === 'demo';
    }

    public function isInactive(): bool
    {
        return $this->status === 'inactive';
    }

    /** Activo o demo: puede usar el panel. No considera la suscripción. */
    public function isOperational(): bool
    {
        return in_array($this->status, self::OPERATIONAL_STATUSES, true);
    }

    public function scopeOperational(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPERATIONAL_STATUSES);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(StoreSubscription::class);
    }

    /** Contacto que solicitó el registro por WhatsApp (NULL si se creó desde el panel). */
    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'registered_by_contact_id');
    }

    /** Solicitudes pendientes de revisión: estado pending y sin decisión. */
    public function scopeAwaitingReview(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING)->whereNull('review_decision');
    }

    /** Talleres cuyo registro por WhatsApp solicitó ese teléfono. */
    public function scopeRegisteredByPhone(Builder $query, string $phone): Builder
    {
        return $query->whereHas('registeredBy', fn (Builder $contact) => $contact->where('phone', Phone::normalize($phone)));
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    /** Comprobantes de pago recibidos por WhatsApp (evidencia, no pagos). */
    public function registrantNotifications(): HasMany
    {
        return $this->hasMany(RegistrantNotification::class);
    }

    public function paymentReceipts(): HasMany
    {
        return $this->hasMany(PaymentReceipt::class);
    }

    public function auditEvents(): HasMany
    {
        return $this->hasMany(StoreAuditEvent::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /** Registro aceptado por el superadmin. No implica que el taller opere. */
    public function isApproved(): bool
    {
        return $this->review_decision === self::REVIEW_APPROVED;
    }

    /** Registro rechazado: terminal (una nueva solicitud crea otro taller). */
    public function isRejected(): bool
    {
        return $this->review_decision === self::REVIEW_REJECTED;
    }

    /** Suscripción vigente (según la regla activa) en $at. */
    public function hasActiveSubscription(?\DateTimeInterface $at = null): bool
    {
        return $this->subscriptions()->current($at)->exists();
    }

    /** Suscripción vigente respaldada por un pago validado en $at (independiente del flag). */
    public function hasValidatedSubscription(?\DateTimeInterface $at = null): bool
    {
        return $this->subscriptions()->withValidatedPayment()->activeAt($at)->exists();
    }

    /**
     * El taller puede operar por WhatsApp.
     *
     * Con subscriptions.enforce_payment_rule: demo opera; active opera solo
     * con suscripción vigente respaldada por un pago validado; pending e
     * inactive nunca operan.
     *
     * Sin el flag (regla anterior): estado operativo Y suscripción vigente
     * (también en demo).
     */
    public function canOperateWorkshop(?\DateTimeInterface $at = null): bool
    {
        if (StoreSubscription::enforcesPaymentRule()) {
            return $this->status === self::STATUS_DEMO
                || ($this->status === self::STATUS_ACTIVE && $this->hasValidatedSubscription($at));
        }

        return $this->isOperational() && $this->hasActiveSubscription($at);
    }

    /** Datos de estado para los eventos de auditoría. */
    public function auditSnapshot(): array
    {
        return [
            'status' => $this->status,
            'review_decision' => $this->review_decision,
        ];
    }
}
