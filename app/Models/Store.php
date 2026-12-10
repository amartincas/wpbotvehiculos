<?php

namespace App\Models;

use App\Support\Phone;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'description',
    'address',
    'public_phone',
    'timezone',
    'personality_type',
    'system_prompt',
    'status',
])]
// wa_*: columnas heredadas (un número por store). El número es central
// (config services.whatsapp); se conservan sin uso hasta la limpieza física.
#[Hidden(['wa_access_token'])]
class Store extends Model
{
    use HasFactory;

    /**
     * Estados operativos (panel y personal por WhatsApp). La vigencia
     * comercial es aparte: ver hasActiveSubscription() / canOperateWorkshop().
     */
    public const OPERATIONAL_STATUSES = ['active', 'demo'];

    /**
     * Un store nuevo nace inactivo hasta que el superadmin lo active
     * (el registro público no debe dar acceso inmediato a la operación).
     */
    protected $attributes = [
        'status' => 'inactive',
        'timezone' => self::DEFAULT_TIMEZONE,
    ];

    public const DEFAULT_TIMEZONE = 'America/Bogota';

    protected function casts(): array
    {
        return [
            'personality_type' => 'string',
            'wa_access_token' => 'encrypted',
            'wa_connected_at' => 'datetime',
        ];
    }

    /** Las credenciales de IA son globales (WhatsAppPlatformSetting). */
    protected function aiProvider(): Attribute
    {
        return Attribute::make(get: fn () => WhatsAppPlatformSetting::current()->ai_provider);
    }

    protected function aiModel(): Attribute
    {
        return Attribute::make(get: fn () => WhatsAppPlatformSetting::current()->ai_model);
    }

    protected function aiApiKey(): Attribute
    {
        return Attribute::make(get: fn () => WhatsAppPlatformSetting::current()->ai_api_key);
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

    /** Suscripción vigente (activa y dentro de su periodo) en $at. */
    public function hasActiveSubscription(?\DateTimeInterface $at = null): bool
    {
        return $this->subscriptions()->current($at)->exists();
    }

    /**
     * El taller puede operar por WhatsApp: estado operativo Y suscripción
     * vigente (también en demo). Sin esto, su personal no obtiene el
     * contexto de taller; los datos se conservan y los propietarios no se
     * ven afectados.
     */
    public function canOperateWorkshop(?\DateTimeInterface $at = null): bool
    {
        return $this->isOperational() && $this->hasActiveSubscription($at);
    }
}
