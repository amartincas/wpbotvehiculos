<?php

namespace App\Filament\Resources\WorkOrders\Pages;

use App\Filament\Resources\WorkOrderResource;
use App\Filament\Resources\WorkOrders\WorkOrderPanelActions;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewWorkOrder extends ViewRecord
{
    protected static string $resource = WorkOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            WorkOrderPanelActions::sendReport(),
            EditAction::make()->label('Corregir orden'),
        ];
    }
}
