<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Auditoría de cambios de la configuración de plataforma: quién, cuándo,
 * qué sección y qué campos. Nunca guarda valores (ni los anteriores ni los
 * nuevos), para no duplicar secretos fuera de su columna cifrada.
 */
#[Fillable(['user_id', 'section', 'action', 'changed_fields'])]
class PlatformSettingAudit extends Model
{
    public const UPDATED_AT = null;

    public const SECTION_WHATSAPP = 'whatsapp';
    public const SECTION_AI = 'ai';
    public const SECTION_WORKSHOPS = 'workshops';

    /** Se guardaron valores desde el panel. */
    public const ACTION_UPDATED = 'updated';
    /** Se borró el bloque del panel para volver al .env. */
    public const ACTION_RESET = 'reset';

    protected function casts(): array
    {
        return ['changed_fields' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
