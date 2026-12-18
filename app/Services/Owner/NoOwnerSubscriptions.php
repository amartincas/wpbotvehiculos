<?php

namespace App\Services\Owner;

use App\Models\Contact;

/**
 * Implementación vigente: todavía no existen planes ni suscripciones de
 * propietarios, así que nadie tiene una suscripción verificable. En modo
 * subscription el acceso queda denegado; en modo open no se consulta.
 */
class NoOwnerSubscriptions implements OwnerEntitlements
{
    public function hasActiveSubscription(Contact $owner): bool
    {
        return false;
    }
}
