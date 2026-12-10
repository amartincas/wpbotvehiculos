<?php

namespace App\Filament\Resources\WorkOrders\Schemas;

use App\Models\Store;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

/**
 * Crear: propuesta completa (se aprueba en la vista previa). Editar:
 * corrección de la orden ya registrada (queda revisión, no envía informe).
 * La declaración de autorización solo se hace con una acción explícita:
 * "Aprobar y enviar" en la vista previa o la casilla de este formulario.
 */
class WorkOrderForm
{
    public static function configure(Schema $schema): Schema
    {
        $isSuperAdmin = (bool) Auth::user()?->is_super_admin;

        return $schema->columns(2)->components([
            Section::make('Vehículo y trabajo')
                ->columns(3)
                ->columnSpanFull()
                ->schema([
                    Select::make('store_id')
                        ->label('Taller')
                        ->options(fn () => Store::orderBy('name')->pluck('name', 'id'))
                        ->required()
                        ->searchable()
                        ->visible(fn (string $operation) => $isSuperAdmin && $operation === 'create'),
                    TextInput::make('plate')->label('Placa')->required()->maxLength(10),
                    DatePicker::make('service_date')->label('Fecha del mantenimiento')->default(now())->maxDate(now())->required(),
                    TextInput::make('mileage')->label('Kilometraje')->numeric()->minValue(0),
                    TextInput::make('brand')->label('Marca')->maxLength(50)->visibleOn('create'),
                    TextInput::make('model')->label('Modelo')->maxLength(60)->visibleOn('create'),
                    TextInput::make('year')->label('Año')->numeric()->minValue(1900)->maxValue(now()->year + 1)->visibleOn('create'),
                    Repeater::make('services')
                        ->label('Trabajos realizados')
                        ->schema([
                            TextInput::make('description')->label('Descripción')->required()->maxLength(500)->columnSpan(2),
                            TextInput::make('cost')->label('Costo')->numeric()->minValue(0)->prefix('$'),
                        ])
                        ->columns(3)
                        ->minItems(1)
                        ->defaultItems(1)
                        ->addActionLabel('Agregar trabajo')
                        ->columnSpanFull(),
                    Textarea::make('notes')->label('Observaciones')->maxLength(2000)->columnSpanFull(),
                    DatePicker::make('next_service_date')->label('Próximo mantenimiento (fecha)'),
                    TextInput::make('next_service_mileage')->label('Próximo mantenimiento (km)')->numeric()->minValue(0),
                ]),

            Section::make('Cliente')
                ->description('Opcional. Sin teléfono, la orden se guarda y el informe queda pendiente.')
                ->columns(2)
                ->columnSpanFull()
                ->schema([
                    TextInput::make('customer_phone')->label('WhatsApp del cliente')->placeholder('573001234567')->tel()->maxLength(20),
                    TextInput::make('customer_name')->label('Nombre del cliente')->maxLength(100),
                    Toggle::make('declare_report_authorization')
                        ->label('Declaro, en nombre del taller, que el cliente autorizó recibir el informe de esta orden por WhatsApp en este número')
                        ->helperText('Es una declaración del taller, no un consentimiento del cliente. Queda registrada con tu usuario y la fecha. No envía el informe ni autoriza comunicaciones comerciales. Si cambias el número, hay que declararla de nuevo.')
                        ->default(false)
                        ->visibleOn('edit')
                        ->columnSpanFull(),
                ]),
        ]);
    }
}
