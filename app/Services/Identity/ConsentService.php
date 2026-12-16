<?php

namespace App\Services\Identity;

use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;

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
 *
 * work_notifications usa la identidad canónica del destinatario de informes
 * (Phone::reportRecipient): un móvil colombiano sin indicativo resuelve al
 * mismo contacto que su forma con 57. Cada registro se hace en una
 * transacción que bloquea la fila del contacto: es el bloqueo común con la
 * validación final del envío del informe (SendWorkOrderReport, T2), de modo
 * que una revocación y un envío se ordenan siempre uno tras otro.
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
            ->whereHas('contact', fn ($q) => $q->where('phone', self::phoneFor($phone, $purpose)))
            ->where('purpose', $purpose)
            ->latest('id')
            ->first();
    }

    /**
     * Último registro del propósito para un contacto. Con $locking la lectura
     * es BLOQUEANTE (LOCK IN SHARE MODE): en REPEATABLE READ lee la última
     * versión confirmada, no la instantánea de la transacción. Úsese dentro
     * de una transacción que ya bloqueó la fila del contacto.
     */
    public function latestForContact(int $contactId, string $purpose, bool $locking = false): ?ContactConsent
    {
        return ContactConsent::query()
            ->where('contact_id', $contactId)
            ->where('purpose', $purpose)
            ->latest('id')
            ->when($locking, fn ($q) => $q->sharedLock())
            ->first();
    }

    /** Teléfono que identifica al contacto de un propósito (canónico para work_notifications). */
    public static function phoneFor(string $phone, string $purpose): string
    {
        return $purpose === ContactConsent::PURPOSE_WORK_NOTIFICATIONS ? Phone::reportRecipient($phone) : Phone::normalize($phone);
    }

    private function record(string $phone, string $purpose, bool $granted, string $source, ?string $reference, ?User $recordedBy): ContactConsent
    {
        if (!in_array($purpose, self::PURPOSES, true)) {
            throw new \InvalidArgumentException("Propósito de consentimiento desconocido: {$purpose}");
        }

        return DB::transaction(function () use ($phone, $purpose, $granted, $source, $reference, $recordedBy) {
            $contactId = $this->identity->contactFor(self::phoneFor($phone, $purpose))->id;

            // Bloqueo común con T2 del envío del informe (misma fila de contacto).
            Contact::whereKey($contactId)->lockForUpdate()->first();

            return ContactConsent::create([
                'contact_id' => $contactId,
                'purpose' => $purpose,
                'granted' => $granted,
                'source' => $source,
                'reference' => $reference,
                'recorded_by_user_id' => $recordedBy?->id,
            ]);
        });
    }
}
