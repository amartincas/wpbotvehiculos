<?php

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Pages\Dashboard as BaseDashboard;

/**
 * Sin widgets propios: muestra los del panel (YesPanelProvider). Los widgets
 * de leads/CRM del restaurante se retiraron.
 */
class Dashboard extends BaseDashboard
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-home';

    protected static ?int $navigationSort = -2;
}
