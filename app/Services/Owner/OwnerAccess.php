<?php

namespace App\Services\Owner;

use App\Models\Contact;
use App\Support\Phone;

/**
 * Punto ÚNICO de autorización del módulo del propietario. Se evalúa en cada
 * operación (herramienta, botón o envío programado), siempre con el contacto
 * recién leído de la base: un registro o una suscripción retirados se
 * aplican al instante.
 *
 * - El propietario debe estar registrado (owner_registered_at). Recibir un
 *   informe de un taller NO registra a nadie.
 * - open: basta el registro. subscription: además OwnerEntitlements.
 *   Un modo desconocido se trata como subscription (se deniega).
 *
 * El acceso a cada vehículo lo decide OwnerVehicleService (vínculo confirmado).
 */
class OwnerAccess
{
    public const MODE_OPEN = 'open';
    public const MODE_SUBSCRIPTION = 'subscription';

    public const NOT_REGISTERED = 'not_registered';
    public const SUBSCRIPTION_REQUIRED = 'subscription_required';

    public function __construct(private readonly OwnerEntitlements $entitlements) {}

    public function mode(): string
    {
        return config('owners.access_mode') === self::MODE_OPEN ? self::MODE_OPEN : self::MODE_SUBSCRIPTION;
    }

    /** @throws OwnerException */
    public function authorize(Contact|int $owner): Contact
    {
        $contact = Contact::find($owner instanceof Contact ? $owner->id : $owner);

        return $this->check($contact);
    }

    /** @throws OwnerException */
    public function authorizePhone(string $phone): Contact
    {
        return $this->check(Contact::where('phone', Phone::normalize($phone))->first());
    }

    /** @throws OwnerException */
    private function check(?Contact $contact): Contact
    {
        if (!$contact?->isRegisteredOwner()) {
            throw new OwnerException(self::NOT_REGISTERED, 'Esta función es solo para propietarios registrados.');
        }

        if ($this->mode() === self::MODE_SUBSCRIPTION && !$this->entitlements->hasActiveSubscription($contact)) {
            throw new OwnerException(self::SUBSCRIPTION_REQUIRED, 'Esta función requiere una suscripción activa de propietario.');
        }

        return $contact;
    }
}
