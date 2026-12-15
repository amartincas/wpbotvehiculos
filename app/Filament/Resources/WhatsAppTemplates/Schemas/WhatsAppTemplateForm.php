<?php

namespace App\Filament\Resources\WhatsAppTemplates\Schemas;

use App\Models\WhatsAppTemplate;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class WhatsAppTemplateForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->schema([

            Select::make('meta_status')
                ->label('Estado en Meta')
                ->options(WhatsAppTemplate::META_STATUSES)
                ->default(WhatsAppTemplate::META_PENDING)
                ->required()
                ->native(false)
                ->helperText('Se registra manualmente tras verificarlo en Meta Business Manager. Solo las plantillas aprobadas se pueden enviar.'),

            Select::make('purpose')
                ->label('Uso automático')
                ->options(WhatsAppTemplate::PURPOSE_LABELS)
                ->placeholder('Ninguno (solo envío manual desde el chat)')
                ->native(false)
                ->helperText('Informe de orden = categoría Utility (operativa). Invitación = categoría Marketing (comercial, exige autorización comercial del contacto). Informe de orden (mapa recomendado, solo datos que toda orden tiene): 1 → plate, 2 → store_name, 3 → service_date, 4 → services. Otras variables del informe: ' . implode(', ', \App\Services\Workshop\WorkOrderReportFormatter::FIELDS) . '. Registro aprobado: person_name, store_name, city. Taller activado (Utility): ' . implode(', ', \App\Services\Registration\WorkshopActivationNotifier::FIELDS) . '. Comprobante rechazado (Utility): ' . implode(', ', \App\Services\Registration\RegistrantNotificationService::RECEIPT_REJECTED_FIELDS) . '.'),

            TextInput::make('name')
                ->label('Nombre Tecnico (Meta)')
                ->placeholder('ej: shipping_update_v2')
                ->helperText('Debe coincidir exactamente con el nombre aprobado en Meta Business Manager. Solo minusculas, guiones bajos, sin espacios.')
                ->required()
                ->maxLength(512),

            TextInput::make('language')
                ->label('Codigo de Idioma')
                ->placeholder('es_CO')
                ->helperText('Codigo BCP-47 del idioma registrado en Meta. Ej: es_CO, en_US, pt_BR.')
                ->default('es_CO')
                ->required()
                ->maxLength(10),

            Select::make('type')
                ->label('Categoria Meta')
                ->options([
                    'utility'        => 'Utility - Transaccional / Informativo',
                    'marketing'      => 'Marketing - Promocional / Re-engagement',
                ])
                ->default('utility')
                ->required()
                ->native(false)
                ->helperText('Debe coincidir con la categoria aprobada por Meta para esta plantilla.'),

            Textarea::make('body_preview')
                ->label('Vista Previa del Cuerpo')
                ->placeholder('Ej: Hola {{1}}, te escribimos de {{2}}.')
                ->helperText('Texto de referencia para los operadores. Usa {{1}}, {{2}}, etc. Este campo NO se envia a Meta.')
                ->rows(4)
                ->required()
                ->maxLength(4096)
                ->columnSpanFull(),

            KeyValue::make('parameters_map')
                ->label('Mapa de Parametros')
                ->keyLabel('Numero de Posicion (ej: 1, 2, 3)')
                ->valueLabel('Campo de la conversación o etiqueta manual')
                ->helperText('La clave es el numero del marcador {{N}}. El valor customer_phone se autocompleta con el telefono del contacto; cualquier otro valor lo escribe el operador al enviar.')
                ->addActionLabel('+ Agregar parametro')
                ->reorderable()
                ->columnSpanFull(),

            Toggle::make('is_reengagement')
                ->label('Plantilla de Re-engagement')
                ->helperText('Activalo si esta plantilla reabre la ventana de 24h de WhatsApp. El bot de IA se reactivara automaticamente cuando el cliente responda.')
                ->onColor('success')
                ->offColor('gray')
                ->default(false)
                ->inline(false)
                ->columnSpanFull(),

            Toggle::make('requires_phone_input')
                ->label('Request Phone Number')
                ->helperText('Enable this for templates intended for new contacts not yet in the chat list.')
                ->onColor('success')
                ->offColor('gray')
                ->default(false)
                ->inline(false)
                ->columnSpanFull(),

        ]);
    }
}
