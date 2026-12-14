<?php

namespace App\Services\Registration;

use App\Models\ContactConsent;
use App\Models\Store;
use App\Models\StoreAuditEvent;
use App\Models\StoreManager;
use App\Models\WhatsAppSession;
use App\Services\Admin\AuditedWrite;
use App\Services\Identity\ConsentService;
use App\Services\Identity\IdentityService;
use App\Services\Notifications\SuperAdminNotifier;
use App\Support\Phone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Registro de talleres por WhatsApp con confirmación explícita.
 *
 * - El teléfono es SIEMPRE el del remitente (lo fija el backend); los datos
 *   propuestos solo son nombre del taller, ciudad y nombre del responsable.
 * - La propuesta queda como borrador en la sesión del remitente
 *   (whatsapp_sessions.registration_draft) con nonce aleatorio, versión,
 *   estado y vencimiento de 30 minutos. Una propuesta nueva reemplaza a la
 *   anterior no confirmada (nonce nuevo: sus botones dejan de valer); si
 *   los datos son idénticos a la vigente, se conserva la vigente.
 * - Confirmar crea el taller en estado `pending`, sin revisar: nunca lo
 *   aprueba ni lo activa (eso es StoreAdminService, por el superadmin).
 * - Confirmar es idempotente: la referencia `wsr:{nonce}` es única, y una
 *   repetición devuelve el taller ya creado.
 * - Si la transacción falla, el borrador se conserva para reintentar.
 * - El aviso a superadmins va después del commit; si falla, el registro
 *   sigue siendo válido.
 *
 * Botones: wsr:{ok|edit|no}:{nonce}:{version}.
 */
class WorkshopRegistrationService
{
    public const BUTTON_PREFIX = 'wsr:';
    public const ACTION_CONFIRM = 'ok';
    public const ACTION_CORRECT = 'edit';
    public const ACTION_CANCEL = 'no';

    public const STATUS_PROPOSED = 'proposed';
    public const STATUS_EDITING = 'editing';

    public const TTL_MINUTES = 30;

    /** Campo => [mínimo, máximo, etiqueta]. */
    private const FIELDS = [
        'workshop_name' => [3, 100, 'nombre del taller'],
        'city' => [2, 100, 'ciudad'],
        'person_name' => [2, 100, 'nombre del responsable'],
    ];

    public const DATA_NOTICE = 'Al confirmar autorizas el tratamiento de tus datos (nombre y número de WhatsApp) para gestionar el registro de tu taller. '
        . 'El taller quedará pendiente de revisión por el equipo de la plataforma; no se activa automáticamente.';

    /** Cierre de la vista previa: la decisión se toma SOLO con los botones. */
    public const BUTTONS_HINT = 'Elige una opción con los botones de este mensaje: Confirmar, Corregir o Cancelar.';

    public function __construct(
        private readonly IdentityService $identity,
        private readonly ConsentService $consents,
        private readonly SuperAdminNotifier $notifier,
    ) {}

    /**
     * Valida y guarda la propuesta como borrador del remitente.
     *
     * @param  array{workshop_name?: mixed, city?: mixed, person_name?: mixed}  $input
     * @return array  borrador guardado
     *
     * @throws RegistrationException
     */
    public function propose(string $senderPhone, array $input): array
    {
        $phone = $this->senderPhone($senderPhone);
        $data = $this->validate($input);
        $this->assertNoPendingRegistration($phone);

        return DB::transaction(function () use ($phone, $data) {
            $session = $this->lockedSession($phone);
            $current = $session->registration_draft;

            // Misma propuesta ya vigente (p. ej. el usuario repite los datos):
            // se conserva tal cual, con su nonce y versión, para que los
            // botones ya enviados sigan valiendo.
            if (is_array($current) && ! $this->isExpired($current)
                && ($current['status'] ?? null) === self::STATUS_PROPOSED && ($current['data'] ?? null) === $data) {
                return $current;
            }

            $draft = [
                'nonce' => bin2hex(random_bytes(16)),
                'version' => 1,
                'status' => self::STATUS_PROPOSED,
                'data' => $data,
                'expires_at' => now()->addMinutes(self::TTL_MINUTES)->toIso8601String(),
            ];

            $session->forceFill(['registration_draft' => $draft])->save();

            return $draft;
        });
    }

    /** Borrador vigente del teléfono (null si no hay o venció). */
    public function draftFor(string $phone): ?array
    {
        $draft = WhatsAppSession::where('phone', Phone::normalize($phone))->value('registration_draft');
        $draft = is_string($draft) ? json_decode($draft, true) : $draft;

        return is_array($draft) && ! $this->isExpired($draft) ? $draft : null;
    }

    /**
     * Confirma la versión vigente del borrador del remitente.
     *
     * @throws RegistrationException
     */
    public function confirm(string $senderPhone, string $nonce, int $version, ?string $wamid): RegistrationResult
    {
        $phone = $this->senderPhone($senderPhone);

        if ($existing = $this->registeredBy($phone, $nonce)) {
            return new RegistrationResult(RegistrationResult::ALREADY_REGISTERED, $existing);
        }

        try {
            $store = DB::transaction(function () use ($phone, $nonce, $version, $wamid) {
                $session = $this->lockedSession($phone);

                // Una confirmación simultánea pudo terminar mientras esperábamos el bloqueo.
                if ($existing = $this->registeredBy($phone, $nonce)) {
                    return $existing;
                }

                $draft = $this->currentDraft($session, $nonce, $version);

                if ($draft['status'] !== self::STATUS_PROPOSED) {
                    throw new RegistrationException(RegistrationException::STALE, 'Esa vista previa está en corrección; confirma la nueva versión.');
                }

                $this->assertNoPendingRegistration($phone);

                $store = $this->createPendingStore($phone, $nonce, $draft['data'], $wamid);
                $session->forceFill(['registration_draft' => null])->save();

                return $store;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Carrera en la referencia única: otra confirmación del mismo nonce ganó.
            $existing = $this->registeredBy($phone, $nonce);
            if ($existing === null) {
                throw $e;
            }

            return new RegistrationResult(RegistrationResult::ALREADY_REGISTERED, $existing);
        } catch (RegistrationException $e) {
            // Confirmación simultánea en MariaDB (REPEATABLE READ): tras esperar
            // el bloqueo, la sesión (lectura bloqueante) ya no tiene borrador,
            // pero la búsqueda del taller dentro de la transacción usa la foto
            // anterior al commit del ganador. Fuera de la transacción sí se ve.
            if ($e->errorCode === RegistrationException::NO_DRAFT && ($existing = $this->registeredBy($phone, $nonce))) {
                return new RegistrationResult(RegistrationResult::ALREADY_REGISTERED, $existing);
            }

            throw $e;
        }

        if (! $store->wasRecentlyCreated) {
            return new RegistrationResult(RegistrationResult::ALREADY_REGISTERED, $store);
        }

        $this->notifySuperAdmins($store, $phone);

        return new RegistrationResult(RegistrationResult::REGISTERED, $store);
    }

    /**
     * «Corregir»: invalida la versión vista (sube la versión) y deja el
     * borrador en edición; la siguiente propuesta genera la nueva vista previa.
     * Repetir el mismo botón no vuelve a subir la versión.
     *
     * @throws RegistrationException
     */
    public function startCorrection(string $senderPhone, string $nonce, int $version): array
    {
        $phone = $this->senderPhone($senderPhone);

        return DB::transaction(function () use ($phone, $nonce, $version) {
            $session = $this->lockedSession($phone);
            $draft = $this->draftWithNonce($session, $nonce);

            if ($draft['status'] === self::STATUS_EDITING && $draft['version'] === $version + 1) {
                return $draft;
            }

            if ($draft['version'] !== $version || $draft['status'] !== self::STATUS_PROPOSED) {
                throw new RegistrationException(RegistrationException::STALE, 'Esa vista previa ya no es la vigente.');
            }

            $draft['version']++;
            $draft['status'] = self::STATUS_EDITING;
            $draft['expires_at'] = now()->addMinutes(self::TTL_MINUTES)->toIso8601String();

            $session->forceFill(['registration_draft' => $draft])->save();

            return $draft;
        });
    }

    /**
     * «Cancelar»: descarta el borrador con ese nonce. Devuelve false si ya no
     * existía (cancelado, confirmado, reemplazado o vencido): idempotente.
     */
    public function cancel(string $senderPhone, string $nonce): bool
    {
        $phone = $this->senderPhone($senderPhone);

        return DB::transaction(function () use ($phone, $nonce) {
            $session = $this->lockedSession($phone);
            $draft = $session->registration_draft;

            if (! is_array($draft) || ! hash_equals((string) ($draft['nonce'] ?? ''), $nonce)) {
                return false;
            }

            $session->forceFill(['registration_draft' => null])->save();

            return true;
        });
    }

    /** Vista previa generada por el backend a partir del borrador guardado (no por la IA). */
    public function previewText(array $draft): string
    {
        $d = $draft['data'];

        return implode("\n", [
            "📋 *Registro de taller* (versión {$draft['version']})",
            "Taller: {$d['workshop_name']}",
            "Ciudad: {$d['city']}",
            "Responsable: {$d['person_name']}",
            'WhatsApp del responsable: este número',
            '',
            self::DATA_NOTICE,
            '',
            self::BUTTONS_HINT,
        ]);
    }

    /** Botones de decisión de la versión vigente (id => título). */
    public function buttons(array $draft): array
    {
        $id = fn (string $action) => self::BUTTON_PREFIX . "{$action}:{$draft['nonce']}:{$draft['version']}";

        return [$id(self::ACTION_CONFIRM) => 'Confirmar', $id(self::ACTION_CORRECT) => 'Corregir', $id(self::ACTION_CANCEL) => 'Cancelar'];
    }

    /** @return array{action: string, nonce: string, version: int}|null */
    public static function parseButton(string $replyId): ?array
    {
        if (! preg_match('/^wsr:(ok|edit|no):([a-f0-9]{32}):(\d+)$/', $replyId, $m)) {
            return null;
        }

        return ['action' => $m[1], 'nonce' => $m[2], 'version' => (int) $m[3]];
    }

    public static function referenceFor(string $nonce): string
    {
        return self::BUTTON_PREFIX . $nonce;
    }

    /** @throws RegistrationException */
    private function senderPhone(string $senderPhone): string
    {
        $phone = Phone::normalizeOrFail($senderPhone);

        if (Phone::platform() !== '' && $phone === Phone::platform()) {
            throw new RegistrationException(RegistrationException::PLATFORM_PHONE, 'El número central de la plataforma no puede registrarse como responsable de un taller.');
        }

        return $phone;
    }

    /** @throws RegistrationException */
    private function validate(array $input): array
    {
        $data = [];
        $errors = [];

        foreach (self::FIELDS as $field => [$min, $max, $label]) {
            $value = $input[$field] ?? null;
            $value = is_scalar($value) ? (string) $value : '';
            $value = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value) ?? '';
            $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
            $length = mb_strlen($value);

            if ($length < $min || $length > $max) {
                $errors[$field] = "El {$label} debe tener entre {$min} y {$max} caracteres.";
            }

            $data[$field] = $value;
        }

        if ($errors !== []) {
            throw new RegistrationException(RegistrationException::INVALID_DATA, implode(' ', $errors), $errors);
        }

        return $data;
    }

    /** @throws RegistrationException */
    private function assertNoPendingRegistration(string $phone): void
    {
        if (Store::awaitingReview()->registeredByPhone($phone)->exists()) {
            throw new RegistrationException(RegistrationException::PENDING_EXISTS, 'Ya tienes un registro de taller pendiente de revisión. Te avisaremos cuando sea revisado.');
        }
    }

    private function lockedSession(string $phone): WhatsAppSession
    {
        $session = WhatsAppSession::forPhone($phone);

        return WhatsAppSession::whereKey($session->getKey())->lockForUpdate()->firstOrFail();
    }

    /** @throws RegistrationException */
    private function draftWithNonce(WhatsAppSession $session, string $nonce): array
    {
        $draft = $session->registration_draft;

        if (! is_array($draft) || ! hash_equals((string) ($draft['nonce'] ?? ''), $nonce)) {
            throw new RegistrationException(RegistrationException::NO_DRAFT, 'Esa propuesta de registro ya no está disponible.');
        }

        if ($this->isExpired($draft)) {
            throw new RegistrationException(RegistrationException::EXPIRED, 'La propuesta de registro venció; vuelve a enviar los datos.');
        }

        return $draft;
    }

    /** @throws RegistrationException */
    private function currentDraft(WhatsAppSession $session, string $nonce, int $version): array
    {
        $draft = $this->draftWithNonce($session, $nonce);

        if ((int) $draft['version'] !== $version) {
            throw new RegistrationException(RegistrationException::STALE, 'Esa vista previa ya no es la vigente.');
        }

        return $draft;
    }

    private function isExpired(array $draft): bool
    {
        return ! isset($draft['expires_at']) || Carbon::parse($draft['expires_at'])->lte(now());
    }

    /** Taller ya creado por este remitente con ese nonce. */
    private function registeredBy(string $phone, string $nonce): ?Store
    {
        return Store::where('registration_reference', self::referenceFor($nonce))->registeredByPhone($phone)->first();
    }

    private function createPendingStore(string $phone, string $nonce, array $data, ?string $wamid): Store
    {
        $contact = $this->identity->contactFor($phone);

        if (blank($contact->name)) {
            $contact->forceFill(['name' => $data['person_name']])->save();
        }

        $store = AuditedWrite::run(AuditedWrite::STORE, function () use ($contact, $nonce, $data) {
            $store = new Store(['name' => $data['workshop_name'], 'city' => $data['city']]);
            $store->forceFill([
                'status' => Store::STATUS_PENDING,
                'registration_reference' => self::referenceFor($nonce),
                'registered_by_contact_id' => $contact->id,
            ])->save();

            return $store;
        });

        StoreManager::create(['store_id' => $store->id, 'name' => $data['person_name'], 'phone' => $phone]);

        $this->consents->grant($phone, ContactConsent::PURPOSE_DATA_PROCESSING, ContactConsent::SOURCE_WHATSAPP, $wamid);

        StoreAuditEvent::record($store->id, StoreAuditEvent::SUBJECT_STORE, $store->id, StoreAuditEvent::STORE_REGISTERED,
            null, ['name' => $store->name, 'city' => $store->city, 'status' => Store::STATUS_PENDING], null, null,
            StoreAuditEvent::SOURCE_WHATSAPP_REGISTRATION);

        return $store;
    }

    /** Después del commit. Un fallo aquí no invalida el registro. */
    private function notifySuperAdmins(Store $store, string $phone): void
    {
        try {
            $this->notifier->notify(implode("\n", [
                '🆕 *Nueva solicitud de registro de taller*',
                "Taller: {$store->name}",
                "Ciudad: {$store->city}",
                "Solicitante: {$phone}",
                'Revísala en el panel de administración.',
            ]));
        } catch (\Throwable $e) {
            Log::warning('REGISTRATION_NOTIFY_FAILED', ['store_id' => $store->id, 'error' => $e::class]);
        }
    }
}
