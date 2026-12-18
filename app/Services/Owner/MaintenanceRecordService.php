<?php

namespace App\Services\Owner;

use App\Models\Contact;
use App\Models\OwnerActivityEvent;
use App\Models\OwnerDraft;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Trabajos y compras DECLARADOS por el propietario. Siempre owner_reported y
 * unverified; nunca son órdenes de taller ni se convierten en ellas. Solo
 * su autor los ve, corrige o elimina; cada cambio queda en
 * owner_activity_events con el antes y el después. Eliminar marca
 * deleted_at (no se borra la fila).
 */
class MaintenanceRecordService
{
    public const SUBJECT = 'maintenance_record';

    /** Imprescindibles: sin ellos no hay registro útil. El resto es opcional. */
    public const REQUIRED = ['event_type', 'event_date', 'description'];

    public const EDITABLE = ['event_type', 'event_date', 'description', 'provider', 'mileage', 'amount', 'notes'];

    public const FIELD_LABELS = [
        'plate' => 'placa',
        'event_type' => 'tipo (mantenimiento, reparación, cambio de componente, compra de repuesto, revisión u otro)',
        'event_date' => 'fecha',
        'description' => 'qué se hizo o qué se compró',
    ];

    private const MAX_MILEAGE = 3_000_000;
    private const MAX_AMOUNT = 999_999_999;

    /**
     * Valida y normaliza los datos. Con $partial solo valida lo recibido (corrección).
     *
     * @throws OwnerException
     */
    public function validate(array $input, bool $partial = false): array
    {
        $data = [];
        $missing = [];

        foreach (self::EDITABLE as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }

            $value = is_string($input[$field]) ? trim($input[$field]) : $input[$field];
            $data[$field] = ($value === '' || $value === null) ? null : $value;
        }

        if (!$partial) {
            foreach (self::REQUIRED as $field) {
                if (blank($data[$field] ?? null)) {
                    $missing[] = $field;
                }
            }
        } else {
            foreach (self::REQUIRED as $field) {
                if (array_key_exists($field, $data) && blank($data[$field])) {
                    $missing[] = $field;
                }
            }
        }

        if ($missing !== []) {
            throw new OwnerException('missing_fields', 'Falta: ' . implode(', ', array_map(fn ($f) => self::FIELD_LABELS[$f] ?? $f, $missing)) . '.', $missing);
        }

        $errors = [];

        if (array_key_exists('event_type', $data) && !array_key_exists((string) $data['event_type'], VehicleMaintenanceRecord::TYPES)) {
            $errors[] = 'El tipo debe ser: ' . implode(', ', array_keys(VehicleMaintenanceRecord::TYPES)) . '.';
        }

        if (array_key_exists('event_date', $data)) {
            $date = $this->date($data['event_date']);
            $today = CarbonImmutable::now(config('owners.timezone'))->startOfDay();

            if ($date === null) {
                $errors[] = 'La fecha debe tener el formato YYYY-MM-DD.';
            } elseif ($date->gt($today)) {
                $errors[] = 'La fecha no puede ser futura: registra solo trabajos o compras ya realizados.';
            } elseif ($date->year < 1950) {
                $errors[] = 'La fecha no es válida.';
            } else {
                $data['event_date'] = $date->format('Y-m-d');
            }
        }

        if (array_key_exists('description', $data) && mb_strlen((string) $data['description']) > 500) {
            $errors[] = 'La descripción admite hasta 500 caracteres.';
        }

        if (($data['provider'] ?? null) !== null && mb_strlen((string) $data['provider']) > 150) {
            $errors[] = 'El taller o establecimiento admite hasta 150 caracteres.';
        }

        if (($data['notes'] ?? null) !== null && mb_strlen((string) $data['notes']) > 1000) {
            $errors[] = 'Las observaciones admiten hasta 1000 caracteres.';
        }

        if (($data['mileage'] ?? null) !== null) {
            $mileage = filter_var($data['mileage'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_MILEAGE]]);
            $mileage === false ? $errors[] = 'El kilometraje debe ser un número entero válido.' : $data['mileage'] = $mileage;
        }

        if (($data['amount'] ?? null) !== null) {
            $amount = filter_var($data['amount'], FILTER_VALIDATE_FLOAT);
            ($amount === false || $amount < 0 || $amount > self::MAX_AMOUNT)
                ? $errors[] = 'El valor pagado debe ser un número positivo, sin separadores.'
                : $data['amount'] = round($amount, 2);
        }

        if ($errors !== []) {
            throw new OwnerException('invalid_data', implode(' ', $errors), $errors);
        }

        return $data;
    }

    /** Registro propio y vigente (no eliminado). @throws OwnerException */
    public function own(Contact $owner, mixed $recordId, bool $locking = false): VehicleMaintenanceRecord
    {
        $id = filter_var($recordId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $record = $id === false ? null : VehicleMaintenanceRecord::active()
            ->where('contact_id', $owner->id)
            ->whereKey($id)
            ->with('vehicle')
            ->when($locking, fn ($q) => $q->lockForUpdate())
            ->first();

        return $record ?? throw new OwnerException('not_found', 'No encontré ese registro entre los tuyos. Solo puedes corregir o eliminar registros que tú creaste (las órdenes de los talleres no se modifican por aquí).');
    }

    public function create(OwnerDraft $draft, Contact $owner, Vehicle $vehicle, array $data, ?string $reference): VehicleMaintenanceRecord
    {
        $record = VehicleMaintenanceRecord::create([
            'contact_id' => $owner->id,
            'vehicle_id' => $vehicle->id,
            'owner_draft_id' => $draft->id,
            'event_type' => $data['event_type'],
            'event_date' => $data['event_date'],
            'description' => $data['description'],
            'provider' => $data['provider'] ?? null,
            'mileage' => $data['mileage'] ?? null,
            'amount' => $data['amount'] ?? null,
            'notes' => $data['notes'] ?? null,
            'source' => VehicleMaintenanceRecord::SOURCE_OWNER_REPORTED,
            'verification_status' => VehicleMaintenanceRecord::UNVERIFIED,
            'revision' => 1,
        ]);

        OwnerActivityEvent::record($owner->id, self::SUBJECT, $record->id, 'created', ['after' => $this->snapshot($record)], $reference);

        return $record;
    }

    /** @throws OwnerException */
    public function update(Contact $owner, int $recordId, int $revision, array $changes, ?string $reference): VehicleMaintenanceRecord
    {
        return DB::transaction(function () use ($owner, $recordId, $revision, $changes, $reference) {
            $record = $this->own($owner, $recordId, locking: true);
            $this->assertRevision($record, $revision);
            $before = $this->snapshot($record);

            $record->forceFill([...$changes, 'revision' => $record->revision + 1])->save();
            OwnerActivityEvent::record($owner->id, self::SUBJECT, $record->id, 'updated', ['before' => $before, 'after' => $this->snapshot($record)], $reference);

            return $record;
        });
    }

    /** @throws OwnerException */
    public function delete(Contact $owner, int $recordId, int $revision, ?string $reference): VehicleMaintenanceRecord
    {
        return DB::transaction(function () use ($owner, $recordId, $revision, $reference) {
            $record = $this->own($owner, $recordId, locking: true);
            $this->assertRevision($record, $revision);

            $record->forceFill(['deleted_at' => now(), 'revision' => $record->revision + 1])->save();
            OwnerActivityEvent::record($owner->id, self::SUBJECT, $record->id, 'deleted', ['before' => $this->snapshot($record)], $reference);

            return $record;
        });
    }

    public function snapshot(VehicleMaintenanceRecord $record): array
    {
        return [
            'plate' => $record->vehicle?->plate,
            'event_type' => $record->event_type,
            'event_date' => $record->event_date?->format('Y-m-d'),
            'description' => $record->description,
            'provider' => $record->provider,
            'mileage' => $record->mileage,
            'amount' => $record->amount !== null ? (float) $record->amount : null,
            'notes' => $record->notes,
            'revision' => $record->revision,
        ];
    }

    /** @throws OwnerException */
    private function assertRevision(VehicleMaintenanceRecord $record, int $revision): void
    {
        if ($record->revision !== $revision) {
            throw new OwnerException('stale', "El registro #{$record->id} cambió después de esta vista previa. No se aplicó nada: pide de nuevo el cambio.");
        }
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        $value = is_string($value) ? trim($value) : '';

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, config('owners.timezone'));

        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }
}
