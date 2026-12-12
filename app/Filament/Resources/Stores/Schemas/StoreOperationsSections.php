<?php

namespace App\Filament\Resources\Stores\Schemas;

use App\Models\Store;
use App\Models\StoreManager;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;

/**
 * Configuración del negocio (información y encargados), compartida por los
 * formularios de crear y editar. Editable por el propio negocio.
 */
class StoreOperationsSections
{
    public static function info(): Section
    {
        return Section::make('Información del negocio')
            ->columns(2)
            ->columnSpanFull()
            ->schema([
                TextInput::make('name')
                    ->label('Nombre')
                    ->required()
                    ->maxLength(255),

                // El taller la consulta; solo el superadmin la modifica. Un
                // campo deshabilitado no se guarda (no se deshidrata).
                TextInput::make('city')
                    ->label('Ciudad')
                    ->maxLength(100)
                    ->disabled(fn (): bool => ! auth()->user()?->is_super_admin),

                TextInput::make('public_phone')
                    ->label('Teléfono público')
                    ->tel()
                    ->maxLength(30),

                TextInput::make('address')
                    ->label('Dirección')
                    ->maxLength(255)
                    ->columnSpanFull(),

                Textarea::make('description')
                    ->label('Descripción')
                    ->rows(3)
                    ->columnSpanFull(),

                Select::make('timezone')
                    ->label('Zona horaria')
                    ->options(fn () => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                    ->searchable()
                    ->default(Store::DEFAULT_TIMEZONE)
                    ->required()
                    ->in(timezone_identifiers_list()),
            ]);
    }

    /**
     * Encargados del negocio con su número PERSONAL de WhatsApp (nunca el
     * número del negocio). Reciben notificaciones; su ventana de 24 h se
     * abre cuando escriben.
     */
    public static function managers(): Section
    {
        return Section::make('Encargados (WhatsApp)')
            ->description('Números personales del personal del negocio que reciben notificaciones por WhatsApp.')
            ->columnSpanFull()
            ->schema([
                Repeater::make('managers')
                    ->relationship()
                    ->label('')
                    ->schema([
                        TextInput::make('name')
                            ->label('Nombre')
                            ->maxLength(100),

                        TextInput::make('phone')
                            ->label('WhatsApp personal')
                            ->placeholder('573001234567')
                            ->helperText('Con código de país, solo números.')
                            ->required()
                            ->regex('/^\d{10,15}$/')
                            ->distinct()
                            ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                                $platform = \App\Support\Phone::platform();

                                if ($platform !== '' && StoreManager::normalizePhone($value) === $platform) {
                                    $fail('Es el número central de la plataforma: registra el número personal del encargado.');
                                }
                            }),

                        Toggle::make('is_active')
                            ->label('Activo')
                            ->default(true)
                            ->inline(false),
                    ])
                    ->columns(3)
                    ->defaultItems(0)
                    ->addActionLabel('Agregar encargado')
                    ->reorderable(false),
            ]);
    }
}
