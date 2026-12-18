<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Trazabilidad del módulo del propietario (solo inserción): vínculos,
 * registros y recordatorios. details guarda el antes/después de cada cambio.
 */
class OwnerActivityEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public static function record(int $contactId, string $subjectType, int $subjectId, string $action, ?array $details = null, ?string $reference = null): self
    {
        return self::create([
            'contact_id' => $contactId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'action' => $action,
            'details' => $details,
            'reference' => $reference,
        ]);
    }
}
