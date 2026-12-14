<?php

namespace App\Filament\Pages;

use App\Models\PlatformSettingAudit;
use App\Models\WhatsAppPlatformSetting;
use App\Services\AI\Providers\AIProviderFactory;
use App\Services\Platform\CheckResult;
use App\Services\Platform\ConnectionChecker;
use App\Services\Platform\PlatformSettings;
use App\Services\Platform\WhatsAppCredentials;
use App\Services\WhatsAppService;
use App\Support\Phone;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Configuración central de la plataforma (solo superusuario).
 *
 * - WhatsApp (número central): Phone Number ID, WABA ID, Access Token y
 *   número visible, guardados en whatsapp_platform_settings (token cifrado).
 * - IA: proveedor (solo los habilitados para el agente), modelo y API key.
 * - Meta App (META_APP_SECRET, META_VERIFY_TOKEN, versión Graph, App ID):
 *   solo lectura, administrada en el .env del servidor.
 *
 * Guardado y validación externa están separados:
 * - Guardar exige campos y formatos válidos. Luego se consulta al servicio:
 *   si RECHAZA (credencial o configuración) no se guarda; si NO RESPONDE,
 *   se guarda igual, quedando "sin verificar" (nunca "conectado").
 * - "Probar" verifica la configuración activa cuando se quiera.
 * - "Usar … del .env" borra solo ese bloque del panel (con confirmación).
 *
 * Los secretos son de solo escritura: nunca se envían al navegador; vacío
 * al guardar = conservar el guardado. Toda operación queda en
 * platform_setting_audits sin valores. La fuente efectiva la decide
 * PlatformSettings (panel > .env).
 */
class WhatsAppPlatformSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';
    protected static ?string $navigationLabel = 'Configuración Plataforma';
    protected static ?string $title = 'Configuración Plataforma';
    protected static ?string $slug = 'whatsapp-platform-settings';

    protected string $view = 'filament.pages.whatsapp-platform-settings-page';

    /** Estado del formulario de WhatsApp (sin secretos). */
    public ?array $whatsapp = [];

    /** Estado del formulario de IA (sin secretos). */
    public ?array $ai = [];

    /** Estado del formulario de registro de talleres (instrucciones de pago). */
    public ?array $workshops = [];

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->is_super_admin;
    }

    public function mount(): void
    {
        $this->fillWhatsAppForm();
        $this->fillAiForm();
        $this->fillWorkshopsForm();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('test_whatsapp_connection')
                ->label('Probar WhatsApp')
                ->icon('heroicon-m-signal')
                ->action(function () {
                    $this->authorizeSuperAdmin();
                    $this->notifyCheck(ConnectionChecker::whatsapp(), 'WhatsApp');
                }),

            Action::make('test_ai_connection')
                ->label('Probar IA')
                ->icon('heroicon-m-cpu-chip')
                ->action(function () {
                    $this->authorizeSuperAdmin();
                    $this->notifyCheck(ConnectionChecker::ai(), 'IA');
                }),

            Action::make('reset_whatsapp_to_env')
                ->label('Usar WhatsApp del .env')
                ->icon('heroicon-m-arrow-uturn-left')
                ->color('gray')
                ->visible(fn () => PlatformSettings::panelHas(PlatformSettings::WHATSAPP_FIELDS))
                ->requiresConfirmation()
                ->modalHeading('¿Usar la configuración de WhatsApp del .env?')
                ->modalDescription(fn () => 'Se borrarán del panel Phone Number ID, WABA ID, Access Token y número visible. '
                    . 'El .env del servidor no se modifica y la configuración de IA no cambia. '
                    . 'El siguiente mensaje que procese la cola usará WHATSAPP_* del .env.'
                    . (PlatformSettings::envWhatsApp()->isComplete()
                        ? ''
                        : ' ⚠️ El .env NO tiene Phone Number ID y Access Token: el bot dejará de recibir y enviar mensajes.'))
                ->modalSubmitActionLabel('Sí, usar el .env')
                ->action(function () {
                    $this->authorizeSuperAdmin();
                    $cleared = PlatformSettings::resetWhatsApp();
                    $this->recordChange(PlatformSettingAudit::SECTION_WHATSAPP, $cleared, PlatformSettingAudit::ACTION_RESET);
                    $this->fillWhatsAppForm();

                    Notification::make()->title('WhatsApp: ahora se usa el .env')->success()->send();
                }),

            Action::make('reset_ai_to_env')
                ->label('Usar IA del .env')
                ->icon('heroicon-m-arrow-uturn-left')
                ->color('gray')
                ->visible(fn () => PlatformSettings::panelHas(PlatformSettings::AI_FIELDS))
                ->requiresConfirmation()
                ->modalHeading('¿Usar la configuración de IA del .env?')
                ->modalDescription(fn () => 'Se borrarán del panel proveedor, modelo y API key. '
                    . 'El .env del servidor no se modifica y la configuración de WhatsApp no cambia. '
                    . 'El siguiente mensaje que procese la cola usará AI_PRIMARY_* del .env.'
                    . (PlatformSettings::envAi()
                        ? ''
                        : ' ⚠️ El .env NO tiene un proveedor primario completo: el agente no podrá responder.'))
                ->modalSubmitActionLabel('Sí, usar el .env')
                ->action(function () {
                    $this->authorizeSuperAdmin();
                    $cleared = PlatformSettings::resetAi();
                    $this->recordChange(PlatformSettingAudit::SECTION_AI, $cleared, PlatformSettingAudit::ACTION_RESET);
                    $this->fillAiForm();

                    Notification::make()->title('IA: ahora se usa el .env')->success()->send();
                }),
        ];
    }

    // ── WhatsApp ────────────────────────────────────────────────────────

    public function whatsappForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('whatsapp')
            ->components([
                Section::make('WhatsApp — número central')
                    ->description('Un único número para toda la plataforma. Al guardar se consulta a Meta: si rechaza las credenciales no se guarda; si no responde, se guarda sin verificar.')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('whatsapp_active_source')
                            ->label('Configuración activa')
                            ->state(fn () => $this->whatsappSourceText())
                            ->columnSpanFull(),

                        TextEntry::make('whatsapp_connection')
                            ->label('Estado de conexión')
                            ->state(fn () => $this->connectionText(PlatformSettings::whatsappConnection(), 'Meta', 'Probar WhatsApp'))
                            ->columnSpanFull(),

                        TextInput::make('wa_phone_number_id')
                            ->label('Phone Number ID')
                            ->helperText('Meta > WhatsApp Manager > Números de teléfono.')
                            ->required()
                            ->regex('/^\d{5,30}$/')
                            ->validationMessages(['regex' => 'Solo dígitos.']),

                        TextInput::make('wa_business_account_id')
                            ->label('WABA ID (WhatsApp Business Account)')
                            ->regex('/^\d{5,30}$/')
                            ->validationMessages(['regex' => 'Solo dígitos.']),

                        TextInput::make('wa_display_phone')
                            ->label('Número de visualización')
                            ->helperText('Con código de país, p. ej. 573001234567. Debe coincidir con el número del Phone Number ID.')
                            ->required()
                            ->rule(fn () => function (string $attribute, $value, Closure $fail) {
                                if (!Phone::isValid((string) $value)) {
                                    $fail('Número inválido: se esperan entre ' . Phone::MIN_DIGITS . ' y ' . Phone::MAX_DIGITS . ' dígitos con código de país.');
                                }
                            }),

                        TextInput::make('wa_access_token')
                            ->label('Access Token')
                            ->password()
                            ->autocomplete('new-password')
                            ->required(fn () => blank($this->savedSecret('wa_access_token')))
                            ->helperText(fn () => $this->secretHelperText('wa_access_token', 'token de usuario del sistema de Meta'))
                            ->columnSpanFull(),
                    ]),

                Section::make('Meta App (administrada en el servidor)')
                    ->description('Protegen el webhook: solo se cambian en el .env del servidor (META_*), nunca desde el panel.')
                    ->columns(2)
                    ->collapsible()
                    ->schema([
                        TextEntry::make('webhook_url')
                            ->label('Webhook URL (Meta App)')
                            ->state(fn () => rtrim((string) config('app.url'), '/') . '/api/whatsapp/webhook')
                            ->copyable()
                            ->columnSpanFull(),

                        TextEntry::make('verify_token_status')
                            ->label('Verify Token (META_VERIFY_TOKEN)')
                            ->state(fn () => filled(config('services.whatsapp.verify_token')) ? '✅ Configurado' : '❌ No configurado'),

                        TextEntry::make('app_secret_status')
                            ->label('App Secret (META_APP_SECRET)')
                            ->state(fn () => filled(config('services.whatsapp.app_secret')) ? '✅ Configurado' : '❌ No configurado — el webhook rechaza todo'),

                        TextEntry::make('graph_version')
                            ->label('Graph API (META_GRAPH_VERSION)')
                            ->state(fn () => (string) config('services.whatsapp.graph_version')),

                        TextEntry::make('app_id')
                            ->label('App ID (META_APP_ID)')
                            ->state(fn () => config('services.whatsapp.app_id') ?: '—'),
                    ]),
            ]);
    }

    public function saveWhatsApp(): void
    {
        $this->authorizeSuperAdmin();

        $data = $this->whatsappForm->getState();
        $settings = WhatsAppPlatformSetting::current();

        $token = filled($data['wa_access_token'] ?? null)
            ? trim((string) $data['wa_access_token'])
            : $this->savedSecret('wa_access_token');

        if (blank($token)) {
            $this->notifyError('Falta el Access Token.');

            return;
        }

        $new = [
            'wa_phone_number_id' => trim((string) $data['wa_phone_number_id']),
            'wa_business_account_id' => filled($data['wa_business_account_id'] ?? null) ? trim((string) $data['wa_business_account_id']) : null,
            'wa_display_phone' => Phone::normalize($data['wa_display_phone'] ?? ''),
            'wa_access_token' => $token,
        ];

        $changed = $this->changedFields($settings, $new, ['wa_access_token']);

        if ($changed === []) {
            Notification::make()->title('Sin cambios en WhatsApp')->info()->send();
            $this->fillWhatsAppForm();

            return;
        }

        $candidate = new WhatsAppCredentials(
            phoneNumberId: $new['wa_phone_number_id'],
            accessToken: $token,
            businessAccountId: (string) $new['wa_business_account_id'],
            displayPhone: $new['wa_display_phone'],
            source: PlatformSettings::SOURCE_PANEL,
        );
        $result = WhatsAppService::checkCredentials($candidate);

        if ($result->rejected()) {
            $this->notifyError('No se guardó: ' . $result->message);

            return;
        }

        $settings->update($new);
        PlatformSettings::recordWhatsAppCheck($candidate, $result);
        $this->recordChange(PlatformSettingAudit::SECTION_WHATSAPP, $changed);
        $this->fillWhatsAppForm();
        $this->notifySaved('WhatsApp', $result, 'Se aplica de inmediato en el webhook y en el siguiente mensaje que procese la cola.');
    }

    protected function fillWhatsAppForm(): void
    {
        $settings = WhatsAppPlatformSetting::current();
        // Sin datos en el panel se precargan los valores (no secretos) del
        // .env para que el superusuario pueda tomar el control desde aquí.
        $base = filled($settings->wa_phone_number_id) ? null : PlatformSettings::whatsapp();

        $this->whatsappForm->fill([
            'wa_phone_number_id' => $base ? ($base->phoneNumberId ?: null) : $settings->wa_phone_number_id,
            'wa_business_account_id' => $base ? ($base->businessAccountId ?: null) : $settings->wa_business_account_id,
            'wa_display_phone' => $base ? ($base->displayPhone ?: null) : $settings->wa_display_phone,
            'wa_access_token' => null,
        ]);
    }

    protected function whatsappSourceText(): string
    {
        $active = PlatformSettings::whatsapp();

        return match ($active->source) {
            PlatformSettings::SOURCE_PANEL => "Panel — número {$active->displayPhone} (Phone Number ID {$active->phoneNumberId}).",
            PlatformSettings::SOURCE_ENV => ".env del servidor (WHATSAPP_*) — número " . ($active->displayPhone ?: 'sin número visible')
                . " (Phone Number ID {$active->phoneNumberId}). El panel aún no tiene credenciales completas: al guardar aquí, el panel pasa a mandar.",
            default => '❌ Sin configurar: el webhook ignora todos los mensajes y no se puede enviar nada.',
        };
    }

    // ── IA ──────────────────────────────────────────────────────────────

    public function aiForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('ai')
            ->components([
                Section::make('Inteligencia artificial')
                    ->description('Proveedor del agente conversacional. Solo se ofrecen proveedores verificados con el ciclo de herramientas del agente. Al guardar se consulta al proveedor: si rechaza la key o el modelo no se guarda; si no responde, se guarda sin verificar.')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('ai_active_source')
                            ->label('Configuración activa')
                            ->state(fn () => $this->aiSourceText())
                            ->columnSpanFull(),

                        TextEntry::make('ai_connection')
                            ->label('Estado de conexión')
                            ->state(fn () => $this->connectionText(PlatformSettings::aiConnection(), 'el proveedor', 'Probar IA'))
                            ->columnSpanFull(),

                        Select::make('ai_provider')
                            ->label('Proveedor')
                            ->options(fn () => array_map(fn (array $cfg) => (string) ($cfg['label'] ?? ''), PlatformSettings::aiProviders()))
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('ai_model', null)),

                        Select::make('ai_model')
                            ->label('Modelo')
                            ->options(function (Get $get) {
                                $models = PlatformSettings::aiProviders()[$get('ai_provider')]['models'] ?? [];

                                return array_combine($models, $models);
                            })
                            ->required(),

                        TextInput::make('ai_api_key')
                            ->label('API Key')
                            ->password()
                            ->autocomplete('new-password')
                            ->required(fn (Get $get) => blank($this->savedSecret('ai_api_key'))
                                || $get('ai_provider') !== WhatsAppPlatformSetting::current()->ai_provider)
                            ->helperText(fn () => $this->secretHelperText('ai_api_key', 'API key del proveedor') . ' Si cambias de proveedor debes ingresar su API key.')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public function saveAi(): void
    {
        $this->authorizeSuperAdmin();

        $data = $this->aiForm->getState();
        $settings = WhatsAppPlatformSetting::current();
        $provider = (string) $data['ai_provider'];
        $config = PlatformSettings::aiProviders()[$provider] ?? null;
        $model = (string) $data['ai_model'];

        if (!$config || !in_array($model, $config['models'], true)) {
            $this->notifyError('Proveedor o modelo no disponible.');

            return;
        }

        $apiKey = filled($data['ai_api_key'] ?? null)
            ? trim((string) $data['ai_api_key'])
            : ($provider === $settings->ai_provider ? $this->savedSecret('ai_api_key') : null);

        if (blank($apiKey)) {
            $this->notifyError('Falta la API key del proveedor seleccionado.');

            return;
        }

        $new = ['ai_provider' => $provider, 'ai_model' => $model, 'ai_api_key' => $apiKey];
        $changed = $this->changedFields($settings, $new, ['ai_api_key']);

        if ($changed === []) {
            Notification::make()->title('Sin cambios en IA')->info()->send();
            $this->fillAiForm();

            return;
        }

        $candidate = PlatformSettings::endpoint($provider, $config['base_url'], $apiKey, $model, PlatformSettings::SOURCE_PANEL);
        $result = AIProviderFactory::fromEndpoint($candidate)->checkModel();

        if ($result->rejected()) {
            $this->notifyError('No se guardó: ' . $result->message);

            return;
        }

        $settings->update($new);
        PlatformSettings::recordAiCheck($candidate, $result);
        $this->recordChange(PlatformSettingAudit::SECTION_AI, $changed);
        $this->fillAiForm();
        $this->notifySaved('IA', $result, 'El agente usa esta configuración desde el siguiente mensaje que procese la cola.');
    }

    protected function fillAiForm(): void
    {
        $settings = WhatsAppPlatformSetting::current();
        $provider = array_key_exists((string) $settings->ai_provider, PlatformSettings::aiProviders()) ? $settings->ai_provider : null;

        $this->aiForm->fill([
            'ai_provider' => $provider,
            'ai_model' => $provider ? $settings->ai_model : null,
            'ai_api_key' => null,
        ]);
    }

    protected function aiSourceText(): string
    {
        $primary = PlatformSettings::aiPrimary();
        $fallback = PlatformSettings::envEndpoint('fallback');
        $fallbackText = match ($fallback['reason']) {
            null => " Respaldo (.env): {$fallback['endpoint']->provider} / {$fallback['endpoint']->model}.",
            PlatformSettings::ENV_AI_NOT_ENABLED => " ⚠️ Respaldo (.env) deshabilitado: «{$fallback['name']}» no está habilitado para el agente.",
            default => ' Sin proveedor de respaldo.',
        };
        $envPrimary = PlatformSettings::envEndpoint('primary');
        $fallbackText .= $envPrimary['reason'] === PlatformSettings::ENV_AI_NOT_ENABLED
            ? " ⚠️ AI_PRIMARY_* del .env deshabilitado: «{$envPrimary['name']}» no está habilitado para el agente."
            : '';
        $ignored = PlatformSettings::ignoredPanelAiProvider();
        $ignoredText = $ignored
            ? " ⚠️ El panel tiene guardado «{$ignored}», que no está habilitado para el agente: se ignora."
            : '';

        if (!$primary) {
            return '❌ Sin configurar: el agente no puede responder.' . $fallbackText . $ignoredText;
        }

        $label = PlatformSettings::aiProviders()[$primary->provider]['label'] ?? $primary->provider;

        return ($primary->source === PlatformSettings::SOURCE_PANEL
            ? "Panel — {$label} / {$primary->model}."
            : ".env del servidor (AI_PRIMARY_*) — {$primary->provider} / {$primary->model}. El panel aún no tiene proveedor, modelo y API key completos: al guardar aquí, el panel pasa a mandar.")
            . $fallbackText . $ignoredText;
    }

    // ── Registro de talleres ───────────────────────────────────────────

    public function workshopsForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('workshops')
            ->components([
                Section::make('Registro de talleres — instrucciones de pago')
                    ->description('El bot envía este texto al responsable cuando confirma el registro de su taller y lo usa si pregunta cómo pagar: precio de la suscripción y medios de pago (cuentas). Se cita tal cual. Vacío: el bot no menciona precios ni pide el comprobante y dice que el equipo enviará las instrucciones. No incluya datos de tarjetas ni contraseñas.')
                    ->schema([
                        Textarea::make('workshop_payment_instructions')
                            ->label('Instrucciones de pago')
                            ->rows(6)
                            ->maxLength(1500),
                    ]),
            ]);
    }

    public function saveWorkshops(): void
    {
        $this->authorizeSuperAdmin();

        $value = trim((string) ($this->workshopsForm->getState()['workshop_payment_instructions'] ?? ''));
        $value = $value === '' ? null : $value;
        $settings = WhatsAppPlatformSetting::current();

        if ((string) $settings->workshop_payment_instructions === (string) $value) {
            Notification::make()->title('Sin cambios en las instrucciones de pago')->info()->send();

            return;
        }

        $settings->update(['workshop_payment_instructions' => $value]);
        $this->recordChange(PlatformSettingAudit::SECTION_WORKSHOPS, ['workshop_payment_instructions']);
        $this->fillWorkshopsForm();

        Notification::make()->title('Instrucciones de pago guardadas')
            ->body('El bot las usa desde el siguiente mensaje que procese la cola.')->success()->send();
    }

    protected function fillWorkshopsForm(): void
    {
        $this->workshopsForm->fill([
            'workshop_payment_instructions' => WhatsAppPlatformSetting::current()->workshop_payment_instructions,
        ]);
    }

    // ── Auditoría y utilidades ─────────────────────────────────────────

    /** @return Collection<int, PlatformSettingAudit> */
    public function getRecentChanges(): Collection
    {
        return PlatformSettingAudit::with('user:id,name,email')->latest('id')->limit(10)->get();
    }

    /** @param array{state: string, kind: ?string, checked_at: ?\DateTimeInterface} $connection */
    protected function connectionText(array $connection, string $service, string $testLabel): string
    {
        $when = $connection['checked_at']?->format('Y-m-d H:i');

        return match (true) {
            $connection['state'] === PlatformSettings::CONNECTED => "✅ Conectado — verificado el {$when}.",
            $connection['state'] === PlatformSettings::FAILED => '❌ ' . ucfirst(CheckResult::kindLabel((string) $connection['kind'])) . " en la última prueba ({$when}). Revisa la configuración.",
            $connection['kind'] === CheckResult::UNAVAILABLE => "⚠️ Sin verificar: {$service} no respondió en la última prueba ({$when}). Usa «{$testLabel}».",
            default => "⚠️ Sin verificar. Usa «{$testLabel}».",
        };
    }

    private function authorizeSuperAdmin(): void
    {
        abort_unless((bool) Auth::user()?->is_super_admin, 403);
    }

    /** Secreto guardado en el panel (nunca se envía al navegador). */
    private function savedSecret(string $field): ?string
    {
        try {
            return WhatsAppPlatformSetting::current()->{$field};
        } catch (DecryptException) {
            return null;
        }
    }

    private function secretHelperText(string $field, string $what): string
    {
        $saved = $this->savedSecret($field);

        return filled($saved)
            ? 'Guardado (termina en …' . mb_substr($saved, -4) . '). Déjalo vacío para conservarlo.'
            : "Obligatorio: aún no hay {$what} guardado en el panel.";
    }

    /**
     * Nombres de los campos que cambian (los secretos se comparan, pero
     * solo se reporta el nombre).
     *
     * @return list<string>
     */
    private function changedFields(WhatsAppPlatformSetting $settings, array $new, array $secrets): array
    {
        $changed = [];

        foreach ($new as $field => $value) {
            $current = in_array($field, $secrets, true) ? $this->savedSecret($field) : $settings->{$field};

            if ((string) $current !== (string) $value) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    private function recordChange(string $section, array $fields, string $action = PlatformSettingAudit::ACTION_UPDATED): void
    {
        PlatformSettingAudit::create([
            'user_id' => Auth::id(),
            'section' => $section,
            'action' => $action,
            'changed_fields' => $fields,
        ]);

        Log::info('PLATFORM_SETTINGS_' . strtoupper($action), ['section' => $section, 'fields' => $fields, 'user_id' => Auth::id()]);
    }

    private function notifySaved(string $what, CheckResult $result, string $applies): void
    {
        if ($result->ok()) {
            Notification::make()->title("{$what} guardado y verificado")->body($applies)->success()->send();

            return;
        }

        Notification::make()
            ->title("{$what} guardado SIN verificar")
            ->body("{$result->message} La configuración ya está activa, pero no se marca como conectada. {$applies}")
            ->warning()
            ->persistent()
            ->send();
    }

    private function notifyCheck(CheckResult $result, string $what): void
    {
        Notification::make()
            ->title("{$what}: " . CheckResult::kindLabel($result->kind))
            ->body($result->message)
            ->status(match ($result->kind) {
                CheckResult::OK => 'success',
                CheckResult::UNAVAILABLE => 'warning',
                default => 'danger',
            })
            ->send();
    }

    private function notifyError(string $message): void
    {
        Notification::make()->title('Configuración no guardada')->body($message)->danger()->persistent()->send();
    }
}
