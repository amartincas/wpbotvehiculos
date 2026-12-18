<?php

namespace App\Services\Owner;

use App\Models\Contact;

/**
 * Derecho comercial del propietario a usar el módulo cuando el acceso es por
 * suscripción (OWNER_ACCESS_MODE=subscription). Contrato desacoplado: cuando
 * existan planes de propietario, se cambia solo la implementación enlazada
 * en el contenedor, sin tocar herramientas ni servicios de dominio.
 */
interface OwnerEntitlements
{
    /** Suscripción activa y verificable. Estar registrado NO equivale a estar suscrito. */
    public function hasActiveSubscription(Contact $owner): bool;
}
