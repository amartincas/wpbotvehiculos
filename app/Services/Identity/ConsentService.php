<?php

namespace App\Services\Identity;

use App\Models\ContactConsent;
use App\Models\User;
use App\Support\Phone;

/**
 * Consentimientos otorgados o revocados POR EL CONTACTO (o registrados por
 * la plataforma con su evidencia), por propósito:
 * - data_processing: tratamiento de datos,
 * - work_notifications: comunicaciones OPERATIVAS (informes),
 * - commercial: comunicaciones COMERCIALES de la plataforma.
 *
 * Tener el teléfono NO implica autorización. Cada cambio es un registro
 * nuevo; el vigente de un propósito es el último. Los propósitos son
 * independientes. Una declaración de un taller no es un consentimiento del
 * cliente y no se guarda aquí (ver WorkOrderReportAuthorization).
 */
class ConsentService
{
    public const PURPOSES = [
        ContactConsent::PURPOSE_DATA_PROCESSING,
        ContactConsent::PURPOSE_WORK_NOTIFICATIONS,
        ContactConsent::PURPOSE_COMMERCIAL,
    ];

    public function __construct(private readonly IdentityService $identity) {}

    public function grant(string $phone, string $purpose, string $source, ?string $reference = null, ?User $recordedBy = null): ContactConsent
    {
        return $this->record($phone, $purpose, true, $source, $reference, $recordedBy);
    }

    public function revoke(string $phone, string $purpose, string $source, ?string $reference = null, ?User $recordedBy = null): ContactConsent
    {
        return $this->record($phone, $purpose, false, $source, $reference, $recordedBy);
    }

    /** Estado vigente (último registro) del propósito para el teléfono. */
    public function hasConsent(string $phone, string $purpose): bool
    {
        return (bool) $this->latest($phone, $purpose)?->granted;
    }

    public function latest(string $phone, string $purpose): ?ContactConsent
    {
        return ContactConsent::query()
            ->whereHas('contact', fn ($q) => $q->where('phone', Phone::normalize($phone)))
            ->where('purpose', $purpose)
            ->latest('id')
            ->first();
    }

    private function record(string $phone, string $purpose, bool $granted, string $source, ?string $reference, ?User $recordedBy): ContactConsent
    {
        if (!in_array($purpose, self::PURPOSES, true)) {
            throw new \InvalidArgumentException("Propósito de consentimiento desconocido: {$purpose}");
        }

        return ContactConsent::create([
            'contact_id' => $this->identity->contactFor($phone)->id,
            'purpose' => $purpose,
            'granted' => $granted,
            'source' => $source,
            'reference' => $reference,
            'recorded_by_user_id' => $recordedBy?->id,
        ]);
    }
}
