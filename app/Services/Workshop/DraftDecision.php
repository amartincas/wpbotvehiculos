<?php

namespace App\Services\Workshop;

use App\Models\WorkOrder;
use App\Models\WorkOrderDraft;

/** Resultado de aprobar o rechazar una propuesta. */
final class DraftDecision
{
    public const APPROVED = 'approved';
    public const ALREADY_APPROVED = 'already_approved';
    public const REJECTED = 'rejected';

    public function __construct(
        public readonly string $code,
        public readonly WorkOrderDraft $draft,
        public readonly ?WorkOrder $order = null,
        public readonly ?ReportRequestResult $report = null,
    ) {}
}
