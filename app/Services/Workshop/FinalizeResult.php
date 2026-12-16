<?php

namespace App\Services\Workshop;

use App\Models\WorkOrder;

/** Resultado de finalizar una orden: alreadyFinalized = ya lo estaba (sin cambios). */
final class FinalizeResult
{
    public function __construct(
        public readonly WorkOrder $order,
        public readonly bool $alreadyFinalized,
    ) {}
}
