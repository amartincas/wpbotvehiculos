<?php

namespace App\Services\Workshop;

use App\Models\WorkOrder;

final class WorkOrderResult
{
    public function __construct(
        public readonly WorkOrder $order,
        public readonly bool $created,
        public readonly ?ReportRequestResult $report = null,
    ) {}
}
