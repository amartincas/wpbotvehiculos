<?php

namespace App\Filament\Pages;

use App\Models\WhatsAppPlatformSetting;
use App\Services\WhatsAppService;
use Filament\Actions\Action;
use BackedEnum;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;

/**
 * Configuración global de la plataforma.
 *
 * - Meta App y número CENTRAL de WhatsApp (solo lectura): webhook, verify
 *   token, app secret, phone_number_id y access token vienen de
 *   config('services.whatsapp') / .env, no de la base de datos.
 * - IA: proveedor, modelo y API key (editable).
 *
 * Los talleres no tienen número propio: todos atienden por el central.
 */
class WhatsAppPlatformSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';
    protected static ?string $navigationLabel = 'Configuración Plataforma';
    protected static ?string $title = 'Configuración Plataforma';
    protected static ?string $slug = 'whatsapp-platform-settings';

    protected string $view = 'filament.pages.whatsapp-platform-settings-page';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->is_super_admin;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('test_whatsapp_connection')
                ->label('Probar número central')
                ->icon('heroicon-m-signal')
                ->action(function () {
                    $result = WhatsAppService::testPlatformConnection();

                    Notification::make()
                        ->title($result['success'] ? '¡Conexión exitosa!' : 'Conexión fallida')
                        ->body($result['message'])
                        ->status($result['success'] ? 'success' : 'danger')
                        ->send();
                }),
        ];
    }

    public function mount(): void
    {
        $this->form->fill(WhatsAppPlatformSetting::current()->only(['ai_provider', 'ai_model', 'ai_api_key']));
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->columns(2)
            ->components([
                Placeholder::make('webhook_url')
                    ->label('Webhook URL (Meta App)')
                    ->content(fn () => rtrim(config('app.url'), '/') . '/api/whatsapp/webhook')
                    ->helperText('Una sola URL para el número central. Se configura una vez en la Meta App.')
                    ->columnSpanFull(),

                Placeholder::make('central_phone')
                    ->label('Número central (WHATSAPP_DISPLAY_PHONE)')
                    ->content(fn () => config('services.whatsapp.display_phone') ?: '❌ No configurado'),

                Placeholder::make('central_phone_number_id')
                    ->label('Phone Number ID (WHATSAPP_PHONE_NUMBER_ID)')
                    ->content(fn () => config('services.whatsapp.phone_number_id') ?: '❌ No configurado — el webhook ignora todo'),

                Placeholder::make('central_access_token')
                    ->label('Access Token (WHATSAPP_ACCESS_TOKEN)')
                    ->content(fn () => filled(config('services.whatsapp.access_token')) ? '✅ Configurado' : '❌ No configurado — no se pueden enviar mensajes'),

                Placeholder::make('central_waba')
                    ->label('WABA ID (WHATSAPP_BUSINESS_ACCOUNT_ID)')
                    ->content(fn () => config('services.whatsapp.business_account_id') ?: '—'),

                Placeholder::make('verify_token_status')
                    ->label('Verify Token (META_VERIFY_TOKEN)')
                    ->content(fn () => filled(config('services.whatsapp.verify_token')) ? '✅ Configurado' : '❌ No configurado'),

                Placeholder::make('app_secret_status')
                    ->label('App Secret (META_APP_SECRET)')
                    ->content(fn () => filled(config('services.whatsapp.app_secret')) ? '✅ Configurado' : '❌ No configurado — el webhook rechaza todo'),

                Placeholder::make('graph_version')
                    ->label('Graph API')
                    ->content(fn () => config('services.whatsapp.graph_version')),

                Placeholder::make('app_id')
                    ->label('App ID (META_APP_ID)')
                    ->content(fn () => config('services.whatsapp.app_id') ?: '—'),

                Select::make('ai_provider')
                    ->label('AI Provider')
                    ->options([
                        'openai' => 'ChatGPT (OpenAI)',
                        'grok' => 'Grok',
                        'gemini' => 'Gemini',
                    ])
                    ->required()
                    ->reactive()
                    ->columnSpan(1),

                Select::make('ai_model')
                    ->label('AI Model')
                    ->options(function (Get $get) {
                        $provider = $get('ai_provider');
                        if (!$provider) {
                            return [];
                        }

                        $models = config("ai.models.{$provider}", []);
                        return array_combine($models, $models);
                    })
                    ->required()
                    ->reactive()
                    ->columnSpan(1),

                TextInput::make('ai_api_key')
                    ->label('AI API Key')
                    ->password()
                    ->revealable()
                    ->required()
                    ->helperText('Encriptada en la base de datos.')
                    ->columnSpanFull(),
            ]);
    }

    public function save(): void
    {
        $settings = WhatsAppPlatformSetting::current();
        $settings->update($this->form->getState());

        Notification::make()
            ->title('Configuración global guardada')
            ->success()
            ->send();
    }
}
