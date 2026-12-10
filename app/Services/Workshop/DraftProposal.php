<?php

namespace App\Services\Workshop;

use App\Models\WorkOrderDraft;

/** Resultado de proponer (o corregir) una orden antes de aprobarla. */
final class DraftProposal
{
    /**
     * @param  list<string>  $missing  obligatorios que faltan (pedir solo esos)
     * @param  list<string>  $errors  datos inválidos
     */
    public function __construct(
        public readonly WorkOrderDraft $draft,
        public readonly bool $changed,
        public readonly array $missing,
        public readonly array $errors,
    ) {}

    public function isComplete(): bool
    {
        return $this->missing === [] && $this->errors === [];
    }
}
