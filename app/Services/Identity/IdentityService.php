<?php

namespace App\Services\Identity;

use App\Models\Contact;
use App\Models\StoreManager;
use App\Services\Conversations\ConversationContext;
use App\Support\Phone;

/**
 * Identidad y roles por teléfono. Única fuente para decidir qué contextos
 * puede usar un teléfono; la IA y los datos recibidos de WhatsApp no
 * intervienen en esta decisión.
 */
class IdentityService
{
    public function resolve(string $phone): PhoneIdentity
    {
        $phone = Phone::normalize($phone);

        $memberships = StoreManager::query()
            ->with('store')
            ->where('phone', $phone)
            ->where('is_active', true)
            ->orderBy('store_id')
            ->get()
            ->filter(fn (StoreManager $membership) => $membership->store !== null)
            ->values();

        return new PhoneIdentity($phone, Contact::where('phone', $phone)->first(), $memberships);
    }

    /**
     * Contextos que el teléfono puede usar AHORA: cada taller operable
     * (estado operativo + suscripción vigente) y el de propietario si está
     * registrado. Sin ninguno, solo el de contacto sin registro.
     *
     * @return list<ConversationContext>
     */
    public function availableContexts(PhoneIdentity $identity): array
    {
        $contexts = $identity->operableWorkshops()
            ->map(fn ($store) => ConversationContext::workshop($store))
            ->all();

        if ($identity->isRegisteredOwner()) {
            $contexts[] = ConversationContext::owner();
        }

        return $contexts !== [] ? array_values($contexts) : [ConversationContext::guest()];
    }

    /** Contexto con esa clave si (y solo si) el teléfono puede usarlo ahora. */
    public function authorizeContext(PhoneIdentity $identity, string $key): ?ConversationContext
    {
        foreach ($this->availableContexts($identity) as $context) {
            if ($context->key() === $key) {
                return $context;
            }
        }

        return null;
    }

    /** Identidad del teléfono, creada si no existe (sin roles). */
    public function contactFor(string $phone): Contact
    {
        return Contact::createOrFirst(['phone' => Phone::normalizeOrFail($phone)]);
    }

    /**
     * Registra el teléfono como propietario (el registro se hace por
     * WhatsApp). Idempotente: conserva la fecha del primer registro.
     */
    public function registerOwner(string $phone, ?string $name = null): Contact
    {
        $contact = $this->contactFor($phone);

        $contact->forceFill([
            'owner_registered_at' => $contact->owner_registered_at ?? now(),
            'name' => $contact->name ?? $name,
        ])->save();

        return $contact;
    }
}
