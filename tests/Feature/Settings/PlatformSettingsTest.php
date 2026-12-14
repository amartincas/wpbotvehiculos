<?php

/*
 * Configuración central de la plataforma (WhatsApp + IA) administrada desde
 * Filament, con fallback al .env. Fuente única: PlatformSettings.
 *
 * En TestCase el .env simulado trae el número central de pruebas
 * (CENTRAL_PHONE_NUMBER_ID / CENTRAL_ACCESS_TOKEN / CENTRAL_DISPLAY_PHONE).
 */

use App\Filament\Pages\SystemStatusPage;
use App\Filament\Pages\WhatsAppPlatformSettingsPage;
use App\Jobs\ProcessWhatsAppMessage;
use App\Models\PlatformSettingAudit;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsAppPlatformSetting;
use App\Services\AI\Providers\AIProviderFactory;
use App\Services\Platform\CheckResult;
use App\Services\Platform\PlatformSettings;
use App\Services\Platform\WhatsAppCredentials;
use App\Services\WhatsAppService;
use App\Support\Phone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

const PS_PNID = '109876543210';
const PS_WABA = '201234567890';
const PS_TOKEN = 'EAAG-panel-token-secret-9f8e';
const PS_DISPLAY = '573105556677';
const PS_AI_KEY = 'sk-panel-ai-secret-1a2b';

/** Credenciales completas del número central guardadas en el panel. */
function panelWhatsApp(array $overrides = []): void
{
    WhatsAppPlatformSetting::current()->update([
        'wa_phone_number_id' => PS_PNID,
        'wa_business_account_id' => PS_WABA,
        'wa_access_token' => PS_TOKEN,
        'wa_display_phone' => PS_DISPLAY,
        ...$overrides,
    ]);
}

/** Meta responde OK al GET del phone_number_id con el número visible indicado. */
function fakeMetaPhone(string $display = '+57 310 555 6677'): void
{
    Http::fake(['graph.facebook.com/*' => Http::response(['display_phone_number' => $display, 'verified_name' => 'Plataforma', 'messages' => [['id' => 'wamid.out']]])]);
}

function superAdmin(): User
{
    return User::factory()->create(['is_super_admin' => true]);
}

class PsReadsPlatformJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public static ?string $seenPhoneId = null;
    public static ?string $seenAiModel = null;

    public function handle(): void
    {
        self::$seenPhoneId = PlatformSettings::whatsapp()->phoneNumberId;
        self::$seenAiModel = PlatformSettings::aiPrimary()?->model;
    }
}

beforeEach(function () {
    config([
        'services.whatsapp.graph_version' => 'v20.0',
        'services.whatsapp.app_secret' => TEST_META_APP_SECRET,
        'services.whatsapp.verify_token' => TEST_META_VERIFY_TOKEN,
        'ai.agent.primary' => ['name' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'api_key' => 'sk-env-primary', 'model' => 'gpt-4o-mini', 'timeout' => 5],
        'ai.agent.fallback' => ['name' => 'xai', 'base_url' => 'https://api.x.ai/v1', 'api_key' => null, 'model' => null],
    ]);
    WhatsAppPlatformSetting::flushCache();
});

describe('fuente de credenciales de WhatsApp', function () {
    it('lee las credenciales del panel (base de datos)', function () {
        panelWhatsApp();

        $credentials = PlatformSettings::whatsapp();

        expect($credentials->source)->toBe(PlatformSettings::SOURCE_PANEL)
            ->and($credentials->phoneNumberId)->toBe(PS_PNID)
            ->and($credentials->accessToken)->toBe(PS_TOKEN)
            ->and($credentials->businessAccountId)->toBe(PS_WABA)
            ->and($credentials->displayPhone)->toBe(PS_DISPLAY);
    });

    it('sin credenciales en el panel usa el .env', function () {
        $credentials = PlatformSettings::whatsapp();

        expect($credentials->source)->toBe(PlatformSettings::SOURCE_ENV)
            ->and($credentials->phoneNumberId)->toBe(TestCase::CENTRAL_PHONE_NUMBER_ID)
            ->and($credentials->accessToken)->toBe(TestCase::CENTRAL_ACCESS_TOKEN)
            ->and($credentials->displayPhone)->toBe(TestCase::CENTRAL_DISPLAY_PHONE);
    });

    it('con el panel incompleto usa el .env completo, sin mezclar campos de las dos fuentes', function () {
        WhatsAppPlatformSetting::current()->update(['wa_phone_number_id' => PS_PNID, 'wa_display_phone' => PS_DISPLAY]);

        $credentials = PlatformSettings::whatsapp();

        expect($credentials->source)->toBe(PlatformSettings::SOURCE_ENV)
            ->and($credentials->phoneNumberId)->toBe(TestCase::CENTRAL_PHONE_NUMBER_ID)
            ->and($credentials->displayPhone)->toBe(TestCase::CENTRAL_DISPLAY_PHONE);
    });

    it('con ambas fuentes completas manda el panel', function () {
        panelWhatsApp();

        expect(PlatformSettings::whatsapp()->phoneNumberId)->toBe(PS_PNID)
            ->and(PlatformSettings::whatsapp()->accessToken)->not->toBe(TestCase::CENTRAL_ACCESS_TOKEN);
    });

    it('sin panel ni .env queda sin configurar', function () {
        config(['services.whatsapp.phone_number_id' => null, 'services.whatsapp.access_token' => null]);

        expect(PlatformSettings::whatsapp()->source)->toBe(PlatformSettings::SOURCE_NONE)
            ->and(WhatsAppService::isConfigured())->toBeFalse();
    });

    it('un token que no se puede descifrar (APP_KEY rotada) cae al .env sin romper', function () {
        panelWhatsApp();
        DB::table('whatsapp_platform_settings')->where('id', 1)->update(['wa_access_token' => 'no-es-un-payload-cifrado']);
        WhatsAppPlatformSetting::flushCache();

        expect(PlatformSettings::whatsapp()->source)->toBe(PlatformSettings::SOURCE_ENV);
    });
});

describe('cifrado de secretos', function () {
    it('guarda el access token y la API key de IA cifrados y los oculta al serializar', function () {
        panelWhatsApp();
        WhatsAppPlatformSetting::current()->update(['ai_provider' => 'openai', 'ai_model' => 'gpt-4o', 'ai_api_key' => PS_AI_KEY]);

        $row = DB::table('whatsapp_platform_settings')->where('id', 1)->first();

        expect($row->wa_access_token)->not->toContain(PS_TOKEN)
            ->and(Crypt::decryptString($row->wa_access_token))->toBe(PS_TOKEN)
            ->and($row->ai_api_key)->not->toContain(PS_AI_KEY)
            ->and(Crypt::decryptString($row->ai_api_key))->toBe(PS_AI_KEY);

        $serialized = json_encode(WhatsAppPlatformSetting::current()->toArray());
        expect($serialized)->not->toContain(PS_TOKEN)->not->toContain(PS_AI_KEY)
            ->and(print_r(PlatformSettings::whatsapp(), true))->not->toContain(PS_TOKEN)
            ->and(print_r(PlatformSettings::aiPrimary(), true))->not->toContain(PS_AI_KEY);
    });
});

describe('página Configuración Plataforma', function () {
    it('solo el superusuario puede abrirla y guardar', function () {
        $workshopUser = User::factory()->create(['store_id' => Store::factory()->subscribed()->create()->id]);

        $this->actingAs($workshopUser)
            ->get(route('filament.admin.pages.whatsapp-platform-settings'))
            ->assertForbidden();

        Livewire::actingAs($workshopUser)->test(WhatsAppPlatformSettingsPage::class)->assertForbidden();

        expect(WhatsAppPlatformSetting::current()->wa_phone_number_id)->toBeNull();

        $this->actingAs(superAdmin())
            ->get(route('filament.admin.pages.whatsapp-platform-settings'))
            ->assertOk();
    });

    it('nunca envía los secretos al navegador (HTML ni estado de Livewire)', function () {
        panelWhatsApp();
        WhatsAppPlatformSetting::current()->update(['ai_provider' => 'openai', 'ai_model' => 'gpt-4o', 'ai_api_key' => PS_AI_KEY]);
        $this->actingAs(superAdmin());

        $page = Livewire::test(WhatsAppPlatformSettingsPage::class);

        $page->assertSee(PS_PNID)
            ->assertSee('…' . substr(PS_TOKEN, -4))
            ->assertDontSee(PS_TOKEN, false)
            ->assertDontSee(PS_AI_KEY, false)
            ->assertDontSee(TestCase::CENTRAL_ACCESS_TOKEN, false);

        expect($page->get('whatsapp')['wa_access_token'])->toBeNull()
            ->and($page->get('ai')['ai_api_key'])->toBeNull()
            ->and(json_encode($page->snapshot))->not->toContain(PS_TOKEN)->not->toContain(PS_AI_KEY);

        $this->get(route('filament.admin.pages.whatsapp-platform-settings'))
            ->assertOk()
            ->assertDontSee(PS_TOKEN, false)
            ->assertDontSee(PS_AI_KEY, false)
            ->assertDontSee(TestCase::CENTRAL_ACCESS_TOKEN, false);
    });

    it('muestra la fuente activa: .env sin panel, panel después de guardar', function () {
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->assertSee('.env del servidor (WHATSAPP_*)')
            ->assertSee('.env del servidor (AI_PRIMARY_*)');

        panelWhatsApp();

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->assertSee('Panel — número ' . PS_DISPLAY);
    });

    it('guarda WhatsApp tras validar contra Meta y registra la auditoría sin valores', function () {
        fakeMetaPhone();
        $admin = superAdmin();
        $this->actingAs($admin);

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('whatsapp.wa_phone_number_id', PS_PNID)
            ->set('whatsapp.wa_business_account_id', PS_WABA)
            ->set('whatsapp.wa_display_phone', PS_DISPLAY)
            ->set('whatsapp.wa_access_token', PS_TOKEN)
            ->call('saveWhatsApp')
            ->assertHasNoErrors()
            ->assertSet('whatsapp.wa_access_token', null);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://graph.facebook.com/v20.0/' . PS_PNID
            && $r->hasHeader('Authorization', 'Bearer ' . PS_TOKEN));

        expect(PlatformSettings::whatsapp()->source)->toBe(PlatformSettings::SOURCE_PANEL)
            ->and(PlatformSettings::whatsapp()->accessToken)->toBe(PS_TOKEN);

        $audit = PlatformSettingAudit::sole();
        expect($audit->user_id)->toBe($admin->id)
            ->and($audit->section)->toBe('whatsapp')
            ->and($audit->changed_fields)->toEqualCanonicalizing(['wa_phone_number_id', 'wa_business_account_id', 'wa_display_phone', 'wa_access_token'])
            ->and(json_encode($audit->toArray()))->not->toContain(PS_TOKEN)->not->toContain(PS_PNID);
    });

    it('un access token vacío al guardar conserva el anterior', function () {
        panelWhatsApp();
        fakeMetaPhone('+57 310 555 0000');
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('whatsapp.wa_display_phone', '573105550000')
            ->set('whatsapp.wa_access_token', '')
            ->call('saveWhatsApp')
            ->assertHasNoErrors();

        $settings = WhatsAppPlatformSetting::current();
        expect($settings->wa_access_token)->toBe(PS_TOKEN)
            ->and($settings->wa_display_phone)->toBe('573105550000')
            ->and(PlatformSettingAudit::sole()->changed_fields)->toBe(['wa_display_phone']);
        // La validación se hizo con el token conservado.
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer ' . PS_TOKEN));
    });

    it('exige el access token si el panel aún no tiene uno', function () {
        fakeMetaPhone();
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('whatsapp.wa_phone_number_id', PS_PNID)
            ->set('whatsapp.wa_display_phone', PS_DISPLAY)
            ->set('whatsapp.wa_access_token', '')
            ->call('saveWhatsApp')
            ->assertHasErrors(['whatsapp.wa_access_token' => 'required']);

        expect(WhatsAppPlatformSetting::current()->wa_phone_number_id)->toBeNull();
        Http::assertNothingSent();
    });

    it('no guarda si Meta rechaza las credenciales ni si el número visible no coincide', function (array $metaResponse, int $status) {
        Http::fake(['graph.facebook.com/*' => Http::response($metaResponse, $status)]);
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('whatsapp.wa_phone_number_id', PS_PNID)
            ->set('whatsapp.wa_business_account_id', PS_WABA)
            ->set('whatsapp.wa_display_phone', PS_DISPLAY)
            ->set('whatsapp.wa_access_token', PS_TOKEN)
            ->call('saveWhatsApp')
            ->assertNotified();

        expect(WhatsAppPlatformSetting::current()->wa_phone_number_id)->toBeNull()
            ->and(PlatformSettingAudit::count())->toBe(0)
            ->and(PlatformSettings::whatsapp()->source)->toBe(PlatformSettings::SOURCE_ENV);
    })->with([
        'token inválido' => [['error' => ['message' => 'Invalid OAuth access token ' . PS_TOKEN]], 401],
        'otro número' => [['display_phone_number' => '+57 300 000 0000'], 200],
    ]);

    it('guarda la IA tras validar proveedor, modelo y key; key vacía con el mismo proveedor la conserva', function () {
        Http::fake(['api.openai.com/*' => Http::response(['id' => 'gpt-4o-mini'])]);
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('ai.ai_provider', 'openai')
            ->set('ai.ai_model', 'gpt-4o-mini')
            ->set('ai.ai_api_key', 'sk-key-secret')
            ->call('saveAi')
            ->assertHasNoErrors()
            ->assertSet('ai.ai_api_key', null);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.openai.com/v1/models/gpt-4o-mini'
            && $r->hasHeader('Authorization', 'Bearer sk-key-secret'));

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('ai.ai_model', 'gpt-4o')
            ->set('ai.ai_api_key', '')
            ->call('saveAi')
            ->assertHasNoErrors();

        $settings = WhatsAppPlatformSetting::current();
        expect($settings->ai_model)->toBe('gpt-4o')
            ->and($settings->ai_api_key)->toBe('sk-key-secret')
            ->and(PlatformSettingAudit::latest('id')->first()->changed_fields)->toBe(['ai_model']);
    });

    it('al cambiar de proveedor exige la API key del nuevo', function () {
        // Simula un segundo proveedor habilitado (hoy solo OpenAI lo está).
        config(['ai.providers.gemini.agent_compatible' => true]);
        WhatsAppPlatformSetting::current()->update(['ai_provider' => 'openai', 'ai_model' => 'gpt-4o', 'ai_api_key' => PS_AI_KEY]);
        Http::fake();
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('ai.ai_provider', 'gemini')
            ->set('ai.ai_model', 'gemini-2.5-flash')
            ->set('ai.ai_api_key', '')
            ->call('saveAi')
            ->assertHasErrors(['ai.ai_api_key' => 'required']);

        expect(WhatsAppPlatformSetting::current()->ai_provider)->toBe('openai');
        Http::assertNothingSent();
    });

    it('no guarda la IA si el proveedor rechaza la key', function () {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Incorrect API key provided']], 401)]);
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('ai.ai_provider', 'openai')
            ->set('ai.ai_model', 'gpt-4o')
            ->set('ai.ai_api_key', 'sk-mala')
            ->call('saveAi')
            ->assertNotified();

        expect(WhatsAppPlatformSetting::current()->ai_api_key)->toBeNull()
            ->and(PlatformSettingAudit::count())->toBe(0);
    });

    it('no ofrece proveedores sin endpoint o sin modelos, aunque estuvieran habilitados', function () {
        config([
            'ai.providers.gemini.agent_compatible' => true,
            'ai.providers.gemini.models' => [],
            'ai.providers.grok.agent_compatible' => true,
            'ai.providers.grok.base_url' => null,
        ]);

        expect(array_keys(PlatformSettings::aiProviders()))->toBe(['openai']);

        $this->actingAs(superAdmin());
        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('ai.ai_provider', 'gemini')
            ->set('ai.ai_model', 'gemini-2.5-flash')
            ->set('ai.ai_api_key', 'g-key')
            ->call('saveAi')
            ->assertHasErrors(['ai.ai_provider']);

        expect(WhatsAppPlatformSetting::current()->ai_provider)->toBeNull();
    });

    it('las acciones de prueba usan la configuración activa', function () {
        panelWhatsApp();
        WhatsAppPlatformSetting::current()->update(['ai_provider' => 'openai', 'ai_model' => 'gpt-4o', 'ai_api_key' => PS_AI_KEY]);
        Http::fake([
            'graph.facebook.com/*' => Http::response(['display_phone_number' => '+57 310 555 6677']),
            'api.openai.com/*' => Http::response(['id' => 'gpt-4o']),
        ]);
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->callAction('test_whatsapp_connection')
            ->callAction('test_ai_connection');

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://graph.facebook.com/v20.0/' . PS_PNID && $r->hasHeader('Authorization', 'Bearer ' . PS_TOKEN));
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.openai.com/v1/models/gpt-4o'
            && $r->hasHeader('Authorization', 'Bearer ' . PS_AI_KEY));
    });
});

describe('selección efectiva del proveedor de IA', function () {
    it('el proveedor y modelo del panel determinan endpoint, modelo y key (si el proveedor está habilitado)', function (string $provider, string $model, string $expectedUrl) {
        config(["ai.providers.{$provider}.agent_compatible" => true]);
        WhatsAppPlatformSetting::current()->update(['ai_provider' => $provider, 'ai_model' => $model, 'ai_api_key' => PS_AI_KEY]);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'ok']]]])]);

        $ai = AIProviderFactory::make();
        $ai->chat([['role' => 'user', 'content' => 'hola']]);

        // Detrás del panel sigue AI_PRIMARY_* del .env (OpenAI).
        expect($ai->name())->toBe($provider . '>openai');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === $expectedUrl
            && $r['model'] === $model
            && $r->hasHeader('Authorization', 'Bearer ' . PS_AI_KEY));
        Http::assertNotSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer sk-env-primary'));
    })->with([
        'openai' => ['openai', 'gpt-4o', 'https://api.openai.com/v1/chat/completions'],
        'grok' => ['grok', 'grok-3-mini', 'https://api.x.ai/v1/chat/completions'],
        'gemini' => ['gemini', 'gemini-2.5-flash', 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions'],
    ]);

    it('con el panel incompleto usa el primario del .env', function () {
        WhatsAppPlatformSetting::current()->update(['ai_provider' => 'grok', 'ai_model' => 'grok-3-mini']);

        $primary = PlatformSettings::aiPrimary();

        expect($primary->source)->toBe(PlatformSettings::SOURCE_ENV)
            ->and($primary->apiKey)->toBe('sk-env-primary');
    });

    it('un proveedor guardado que ya no está disponible no se usa', function () {
        WhatsAppPlatformSetting::current()->update(['ai_provider' => 'gemini', 'ai_model' => 'gemini-2.5-flash', 'ai_api_key' => PS_AI_KEY]);
        config(['ai.providers.gemini.models' => []]);

        expect(PlatformSettings::aiPrimary()->source)->toBe(PlatformSettings::SOURCE_ENV);
    });

    it('el fallback del .env (OpenAI) sigue detrás del primario del panel', function () {
        config(['ai.agent.fallback' => ['name' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'api_key' => 'sk-fallback', 'model' => 'gpt-4o-mini']]);
        WhatsAppPlatformSetting::current()->update(['ai_provider' => 'openai', 'ai_model' => 'gpt-4o', 'ai_api_key' => PS_AI_KEY]);

        // panel > AI_PRIMARY_* > AI_FALLBACK_*
        expect(AIProviderFactory::make()->name())->toBe('openai>openai>openai');
    });

    it('la transcripción nunca envía a OpenAI la key de otro proveedor', function () {
        WhatsAppPlatformSetting::current()->update(['ai_provider' => 'grok', 'ai_model' => 'grok-3-mini', 'ai_api_key' => 'xai-key']);
        expect(PlatformSettings::transcriptionApiKey())->toBe('sk-env-primary');

        config(['ai.agent.primary.api_key' => null]);
        expect(PlatformSettings::transcriptionApiKey())->toBeNull();

        WhatsAppPlatformSetting::current()->update(['ai_provider' => 'openai', 'ai_model' => 'gpt-4o', 'ai_api_key' => PS_AI_KEY]);
        expect(PlatformSettings::transcriptionApiKey())->toBe(PS_AI_KEY);
    });
});

describe('procesos de cola', function () {
    it('un job toma la configuración guardada aunque el worker la tuviera memoizada', function () {
        config(['queue.default' => 'sync']);
        panelWhatsApp();
        WhatsAppPlatformSetting::current()->update(['ai_provider' => 'openai', 'ai_model' => 'gpt-4o', 'ai_api_key' => PS_AI_KEY]);

        // El worker ya leyó la configuración (memo del proceso)...
        expect(PlatformSettings::whatsapp()->phoneNumberId)->toBe(PS_PNID);

        // ...y otro proceso (el panel) la cambia directamente en la BD.
        DB::table('whatsapp_platform_settings')->where('id', 1)->update(['wa_phone_number_id' => '555000111', 'ai_model' => 'gpt-4o-mini']);
        expect(PlatformSettings::whatsapp()->phoneNumberId)->toBe(PS_PNID);

        PsReadsPlatformJob::dispatch();

        expect(PsReadsPlatformJob::$seenPhoneId)->toBe('555000111')
            ->and(PsReadsPlatformJob::$seenAiModel)->toBe('gpt-4o-mini');
    });
});

describe('consumidores con la fuente centralizada', function () {
    beforeEach(function () {
        panelWhatsApp();
        Http::fake([
            'graph.facebook.com/v20.0/media-1' => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=1']),
            'lookaside.fbsbx.com/*' => Http::response('bytes', 200, ['Content-Type' => 'image/jpeg']),
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]]),
        ]);
    });

    it('el envío usa el phone_number_id y el token del panel', function () {
        expect(WhatsAppService::sendMessage('573001112233', 'hola'))->toBeTrue();

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://graph.facebook.com/v20.0/' . PS_PNID . '/messages'
            && $r->hasHeader('Authorization', 'Bearer ' . PS_TOKEN));
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), TestCase::CENTRAL_PHONE_NUMBER_ID)
            || $r->hasHeader('Authorization', 'Bearer ' . TestCase::CENTRAL_ACCESS_TOKEN));
    });

    it('la descarga de media usa el token del panel', function () {
        expect(WhatsAppService::downloadMedia('media-1'))->not->toBeNull();

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'media-1') && $r->hasHeader('Authorization', 'Bearer ' . PS_TOKEN));
    });

    it('el webhook acepta el número del panel e ignora el del .env', function () {
        config(['services.whatsapp.app_secret' => TEST_META_APP_SECRET]);
        Queue::fake();

        postMetaWebhook(metaPayload(metaChange(TestCase::CENTRAL_PHONE_NUMBER_ID, [metaTextMessage('573001112233', 'viejo')])))->assertOk();
        Queue::assertNothingPushed();

        postMetaWebhook(metaPayload(metaChange(PS_PNID, [metaTextMessage('573001112233', 'nuevo')])))->assertOk();
        Queue::assertPushed(ProcessWhatsAppMessage::class, fn ($job) => $job->messageBody === 'nuevo');
    });

    it('el número visible y el estado del sistema salen del panel', function () {
        expect(Phone::platform())->toBe(PS_DISPLAY);

        $this->actingAs(superAdmin());
        Livewire::test(SystemStatusPage::class)
            ->assertSee(PS_DISPLAY)
            ->assertSee('fuente: panel')
            ->assertDontSee(PS_TOKEN, false);
    });
});

describe('logs', function () {
    it('guardar, validar, probar y operar no registran credenciales', function () {
        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            $logs[] = $event->message . ' ' . json_encode($event->context);
        });

        // Primero Meta rechaza (con un mensaje que incluye el token); luego acepta.
        $metaOk = false;
        Http::fake([
            'graph.facebook.com/v20.0/' . PS_PNID . '/messages' => Http::response(['error' => ['message' => 'nope']], 400),
            'graph.facebook.com/*' => function () use (&$metaOk) {
                return $metaOk
                    ? Http::response(['display_phone_number' => '+57 310 555 6677'])
                    : Http::response(['error' => ['message' => 'bad token ' . PS_TOKEN]], 401);
            },
            'api.openai.com/*' => Http::response(['id' => 'gpt-4o']),
        ]);
        $this->actingAs(superAdmin());
        $page = Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('whatsapp.wa_phone_number_id', PS_PNID)
            ->set('whatsapp.wa_business_account_id', PS_WABA)
            ->set('whatsapp.wa_display_phone', PS_DISPLAY)
            ->set('whatsapp.wa_access_token', PS_TOKEN)
            ->call('saveWhatsApp');
        $page->assertDontSee(PS_TOKEN, false);
        expect(WhatsAppService::checkCredentials(new WhatsAppCredentials(PS_PNID, PS_TOKEN, '', PS_DISPLAY, 'panel'))->message)->not->toContain(PS_TOKEN);

        // Guardado correcto + envío fallido + IA.
        $metaOk = true;
        $page->call('saveWhatsApp');
        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('ai.ai_provider', 'openai')
            ->set('ai.ai_model', 'gpt-4o')
            ->set('ai.ai_api_key', PS_AI_KEY)
            ->call('saveAi')
            ->callAction('test_ai_connection');
        WhatsAppService::sendMessage('573001112233', 'hola');

        expect(PlatformSettings::whatsapp()->source)->toBe(PlatformSettings::SOURCE_PANEL)
            ->and(collect($logs)->contains(fn ($l) => str_contains($l, 'PLATFORM_SETTINGS_UPDATED')))->toBeTrue();

        foreach ($logs as $line) {
            expect($line)->not->toContain(PS_TOKEN)->not->toContain(PS_AI_KEY);
        }
    });
});

/*
 * Ajustes finales: volver al .env por bloque, guardado separado de la
 * validación externa, estado de conexión honesto y proveedores habilitados.
 */

function panelAi(string $provider = 'openai', string $model = 'gpt-4o'): void
{
    WhatsAppPlatformSetting::current()->update(['ai_provider' => $provider, 'ai_model' => $model, 'ai_api_key' => PS_AI_KEY]);
}

/** Todo lo que el navegador o la sesión podrían recibir (notificaciones incluidas). */
function exposedState($component): string
{
    return $component->html() . json_encode($component->snapshot) . json_encode(session()->all());
}

describe('volver al .env por bloque', function () {
    it('WhatsApp vuelve al .env sin tocar la IA, con confirmación y auditoría sin secretos', function () {
        panelWhatsApp();
        panelAi();
        $admin = superAdmin();
        $this->actingAs($admin);

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->assertActionExists('reset_whatsapp_to_env', fn (\Filament\Actions\Action $a) => $a->isConfirmationRequired())
            ->callAction('reset_whatsapp_to_env')
            ->assertNotified('WhatsApp: ahora se usa el .env')
            ->assertSet('whatsapp.wa_phone_number_id', TestCase::CENTRAL_PHONE_NUMBER_ID);

        $settings = WhatsAppPlatformSetting::current();
        expect($settings->wa_phone_number_id)->toBeNull()
            ->and($settings->getRawOriginal('wa_access_token'))->toBeNull()
            ->and($settings->wa_display_phone)->toBeNull()
            ->and(PlatformSettings::whatsapp()->source)->toBe(PlatformSettings::SOURCE_ENV)
            ->and(PlatformSettings::whatsapp()->accessToken)->toBe(TestCase::CENTRAL_ACCESS_TOKEN)
            // La IA queda intacta.
            ->and($settings->ai_api_key)->toBe(PS_AI_KEY)
            ->and(PlatformSettings::aiPrimary()->source)->toBe(PlatformSettings::SOURCE_PANEL)
            // El .env no se toca.
            ->and(config('services.whatsapp.access_token'))->toBe(TestCase::CENTRAL_ACCESS_TOKEN);

        $audit = PlatformSettingAudit::sole();
        expect($audit->action)->toBe(PlatformSettingAudit::ACTION_RESET)
            ->and($audit->section)->toBe('whatsapp')
            ->and($audit->user_id)->toBe($admin->id)
            ->and($audit->changed_fields)->toEqualCanonicalizing(['wa_phone_number_id', 'wa_business_account_id', 'wa_access_token', 'wa_display_phone'])
            ->and(json_encode($audit->toArray()))->not->toContain(PS_TOKEN);
    });

    it('la IA vuelve al .env sin tocar WhatsApp', function () {
        panelWhatsApp();
        panelAi();
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->assertActionExists('reset_ai_to_env', fn (\Filament\Actions\Action $a) => $a->isConfirmationRequired())
            ->callAction('reset_ai_to_env')
            ->assertNotified('IA: ahora se usa el .env');

        $settings = WhatsAppPlatformSetting::current();
        expect($settings->ai_provider)->toBeNull()
            ->and($settings->getRawOriginal('ai_api_key'))->toBeNull()
            ->and(PlatformSettings::aiPrimary()->source)->toBe(PlatformSettings::SOURCE_ENV)
            ->and(PlatformSettings::aiPrimary()->apiKey)->toBe('sk-env-primary')
            // WhatsApp queda intacto.
            ->and($settings->wa_access_token)->toBe(PS_TOKEN)
            ->and(PlatformSettings::whatsapp()->source)->toBe(PlatformSettings::SOURCE_PANEL)
            ->and(PlatformSettingAudit::sole()->only(['section', 'action', 'changed_fields']))
            ->toBe(['section' => 'ai', 'action' => 'reset', 'changed_fields' => ['ai_provider', 'ai_model', 'ai_api_key']]);
    });

    it('las acciones no se ofrecen si el panel no tiene ese bloque', function () {
        panelAi();
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->assertActionHidden('reset_whatsapp_to_env')
            ->assertActionVisible('reset_ai_to_env');
    });

    it('la confirmación advierte si el .env no tiene credenciales completas', function () {
        panelWhatsApp();
        config(['services.whatsapp.access_token' => null]);
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->assertActionExists('reset_whatsapp_to_env', fn (\Filament\Actions\Action $a) => str_contains((string) $a->getModalDescription(), 'dejará de recibir y enviar'));
    });

    it('un usuario de taller no puede restablecer', function () {
        panelWhatsApp();
        $this->actingAs(User::factory()->create(['store_id' => Store::factory()->subscribed()->create()->id]));

        Livewire::test(WhatsAppPlatformSettingsPage::class)->assertForbidden();

        expect(WhatsAppPlatformSetting::current()->wa_phone_number_id)->toBe(PS_PNID);
    });
});

describe('guardado separado de la validación externa', function () {
    it('guarda WhatsApp si Meta no responde, pero no lo marca como conectado', function (Closure $meta) {
        Http::fake(['graph.facebook.com/*' => $meta]);
        $this->actingAs(superAdmin());

        $page = Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('whatsapp.wa_phone_number_id', PS_PNID)
            ->set('whatsapp.wa_business_account_id', PS_WABA)
            ->set('whatsapp.wa_display_phone', PS_DISPLAY)
            ->set('whatsapp.wa_access_token', PS_TOKEN)
            ->call('saveWhatsApp')
            ->assertHasNoErrors()
            ->assertNotified('WhatsApp guardado SIN verificar');

        expect(PlatformSettings::whatsapp()->source)->toBe(PlatformSettings::SOURCE_PANEL)
            ->and(PlatformSettings::whatsapp()->accessToken)->toBe(PS_TOKEN)
            ->and(PlatformSettings::whatsappConnection()['state'])->toBe(PlatformSettings::UNVERIFIED)
            ->and(PlatformSettings::whatsappConnection()['kind'])->toBe(CheckResult::UNAVAILABLE)
            ->and(PlatformSettingAudit::sole()->action)->toBe('updated');

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->assertSee('Sin verificar: Meta no respondió')
            ->assertDontSee('✅ Conectado');
        Livewire::test(SystemStatusPage::class)
            ->assertSee('⚠️ Sin verificar')
            ->assertDontSee('✅ Conectado');
    })->with([
        'HTTP 503' => [fn () => fn () => Http::response(['error' => ['message' => 'Service temporarily unavailable', 'code' => 2]], 503)],
        'rate limit' => [fn () => fn () => Http::response(['error' => ['message' => 'Too many calls', 'code' => 4]], 400)],
        'timeout' => [fn () => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out')],
    ]);

    it('guarda la IA si el proveedor no responde, sin marcarla como conectada', function () {
        Http::fake(['api.openai.com/*' => Http::response('overloaded', 503)]);
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('ai.ai_provider', 'openai')
            ->set('ai.ai_model', 'gpt-4o')
            ->set('ai.ai_api_key', PS_AI_KEY)
            ->call('saveAi')
            ->assertHasNoErrors()
            ->assertNotified('IA guardado SIN verificar');

        expect(PlatformSettings::aiPrimary()->source)->toBe(PlatformSettings::SOURCE_PANEL)
            ->and(PlatformSettings::aiConnection()['state'])->toBe(PlatformSettings::UNVERIFIED);
    });

    it('mantiene la validación de formato aunque no haya llamada externa', function () {
        Http::fake();
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('whatsapp.wa_phone_number_id', 'abc')
            ->set('whatsapp.wa_business_account_id', 'x1')
            ->set('whatsapp.wa_display_phone', '12')
            ->set('whatsapp.wa_access_token', PS_TOKEN)
            ->call('saveWhatsApp')
            ->assertHasErrors(['whatsapp.wa_phone_number_id', 'whatsapp.wa_business_account_id', 'whatsapp.wa_display_phone']);

        Http::assertNothingSent();
        expect(WhatsAppPlatformSetting::current()->wa_phone_number_id)->toBeNull();
    });

    it('conectado solo tras una prueba exitosa y solo mientras no cambien las credenciales', function () {
        panelWhatsApp();
        $this->actingAs(superAdmin());
        expect(PlatformSettings::whatsappConnection()['state'])->toBe(PlatformSettings::UNVERIFIED);

        $metaOk = false;
        Http::fake(['graph.facebook.com/*' => function () use (&$metaOk) {
            return $metaOk
                ? Http::response(['display_phone_number' => '+57 310 555 6677'])
                : Http::response(['error' => ['message' => 'Error validating access token', 'code' => 190]], 400);
        }]);

        // Prueba fallida por credencial: rechazado, nunca conectado.
        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->callAction('test_whatsapp_connection')
            ->assertNotified('WhatsApp: credencial rechazada');
        expect(PlatformSettings::whatsappConnection()['state'])->toBe(PlatformSettings::FAILED);
        Livewire::test(SystemStatusPage::class)->assertSee('❌ Rechazado')->assertDontSee('✅ Conectado');

        // Prueba exitosa: conectado.
        $metaOk = true;
        Livewire::test(WhatsAppPlatformSettingsPage::class)->callAction('test_whatsapp_connection');
        expect(PlatformSettings::whatsappConnection()['state'])->toBe(PlatformSettings::CONNECTED);
        Livewire::test(SystemStatusPage::class)->assertSee('✅ Conectado');

        // Cambian las credenciales (otro proceso): deja de estar conectado.
        DB::table('whatsapp_platform_settings')->where('id', 1)->update(['wa_access_token' => Crypt::encryptString('otro-token')]);
        WhatsAppPlatformSetting::flushCache();
        expect(PlatformSettings::whatsappConnection()['state'])->toBe(PlatformSettings::UNVERIFIED);
    });

    it('clasifica los errores de Meta en autenticación, configuración o disponibilidad', function (Closure $meta, string $kind) {
        Http::fake(['graph.facebook.com/*' => $meta]);

        $result = WhatsAppService::checkCredentials(new WhatsAppCredentials(PS_PNID, PS_TOKEN, '', PS_DISPLAY, 'panel'));

        expect($result->kind)->toBe($kind)
            ->and($result->message)->not->toContain(PS_TOKEN);
    })->with([
        'token inválido (190)' => [fn () => fn () => Http::response(['error' => ['message' => 'Invalid OAuth ' . PS_TOKEN, 'code' => 190]], 400), CheckResult::AUTH],
        'sin permiso (403)' => [fn () => fn () => Http::response(['error' => ['message' => 'no', 'code' => 10]], 403), CheckResult::AUTH],
        'ID inexistente (100)' => [fn () => fn () => Http::response(['error' => ['message' => 'Unsupported get request', 'code' => 100]], 400), CheckResult::CONFIG],
        'número distinto' => [fn () => fn () => Http::response(['display_phone_number' => '+57 300 000 0000']), CheckResult::CONFIG],
        'límite de tasa (4)' => [fn () => fn () => Http::response(['error' => ['message' => 'rate', 'code' => 4]], 400), CheckResult::UNAVAILABLE],
        'caído (502)' => [fn () => fn () => Http::response('bad gateway', 502), CheckResult::UNAVAILABLE],
        'timeout' => [fn () => fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out'), CheckResult::UNAVAILABLE],
        'correcto' => [fn () => fn () => Http::response(['display_phone_number' => '+57 310 555 6677']), CheckResult::OK],
    ]);

    it('clasifica los errores del proveedor de IA', function (Closure $api, string $kind) {
        Http::fake(['api.openai.com/*' => $api]);

        $result = AIProviderFactory::fromEndpoint(PlatformSettings::endpoint('openai', 'https://api.openai.com/v1', PS_AI_KEY, 'gpt-4o', 'panel'))->checkModel();

        expect($result->kind)->toBe($kind)
            ->and($result->message)->not->toContain(PS_AI_KEY);
    })->with([
        'key inválida' => [fn () => fn () => Http::response(['error' => ['message' => 'Incorrect API key provided: ' . PS_AI_KEY]], 401), CheckResult::AUTH],
        'modelo inexistente' => [fn () => fn () => Http::response(['error' => ['message' => 'The model does not exist']], 404), CheckResult::CONFIG],
        'límite de tasa' => [fn () => fn () => Http::response('slow down', 429), CheckResult::UNAVAILABLE],
        'caído' => [fn () => fn () => Http::response('down', 503), CheckResult::UNAVAILABLE],
        'timeout' => [fn () => fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out'), CheckResult::UNAVAILABLE],
        'correcto' => [fn () => fn () => Http::response(['id' => 'gpt-4o']), CheckResult::OK],
    ]);
});

describe('jobs consecutivos', function () {
    it('cada job toma la configuración vigente: panel → .env → panel nuevo', function () {
        config(['queue.default' => 'sync']);
        panelWhatsApp();
        panelAi();

        PsReadsPlatformJob::dispatch();
        expect(PsReadsPlatformJob::$seenPhoneId)->toBe(PS_PNID)
            ->and(PsReadsPlatformJob::$seenAiModel)->toBe('gpt-4o');

        // Otro proceso (el panel) vuelve al .env; este proceso tenía memo.
        DB::table('whatsapp_platform_settings')->where('id', 1)->update([
            'wa_phone_number_id' => null, 'wa_access_token' => null, 'ai_provider' => null, 'ai_model' => null, 'ai_api_key' => null,
        ]);
        PsReadsPlatformJob::dispatch();
        expect(PsReadsPlatformJob::$seenPhoneId)->toBe(TestCase::CENTRAL_PHONE_NUMBER_ID)
            ->and(PsReadsPlatformJob::$seenAiModel)->toBe('gpt-4o-mini');

        // ...y luego guarda credenciales nuevas.
        DB::table('whatsapp_platform_settings')->where('id', 1)->update([
            'wa_phone_number_id' => '777000111', 'wa_access_token' => Crypt::encryptString('nuevo-token'),
            'ai_provider' => 'openai', 'ai_model' => 'gpt-4o', 'ai_api_key' => Crypt::encryptString('sk-nueva'),
        ]);
        PsReadsPlatformJob::dispatch();
        expect(PsReadsPlatformJob::$seenPhoneId)->toBe('777000111')
            ->and(PsReadsPlatformJob::$seenAiModel)->toBe('gpt-4o');
    });

    it('el job real de mensajes envía con las credenciales vigentes en cada ejecución', function () {
        config(['queue.default' => 'sync']);
        panelWhatsApp();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);

        WhatsAppService::sendMessage('573001112233', 'uno');
        DB::table('whatsapp_platform_settings')->where('id', 1)->update(['wa_phone_number_id' => null, 'wa_access_token' => null]);
        PsReadsPlatformJob::dispatch(); // el siguiente job descarta el memo
        WhatsAppService::sendMessage('573001112233', 'dos');

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), PS_PNID) && ($r['text']['body'] ?? null) === 'uno');
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), TestCase::CENTRAL_PHONE_NUMBER_ID) && ($r['text']['body'] ?? null) === 'dos');
    });
});

describe('proveedores no habilitados para el agente', function () {
    it('solo OpenAI está habilitado por defecto', function () {
        expect(array_keys(PlatformSettings::aiProviders()))->toBe(['openai'])
            ->and(config('ai.providers.grok.agent_compatible'))->toBeFalse()
            ->and(config('ai.providers.gemini.agent_compatible'))->toBeFalse();
    });

    it('no se pueden elegir en el panel', function (string $provider, string $model) {
        Http::fake();
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->set('ai.ai_provider', $provider)
            ->set('ai.ai_model', $model)
            ->set('ai.ai_api_key', 'otra-key')
            ->call('saveAi')
            ->assertHasErrors(['ai.ai_provider']);

        expect(WhatsAppPlatformSetting::current()->ai_provider)->toBeNull();
        Http::assertNothingSent();
    })->with([
        'grok' => ['grok', 'grok-3-mini'],
        'gemini' => ['gemini', 'gemini-2.5-flash'],
    ]);

    it('un proveedor no habilitado guardado antes se ignora: el agente usa el .env y se avisa', function (string $provider, string $model, string $host) {
        panelAi($provider, $model);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'ok']]], 'id' => 'gpt-4o-mini'])]);

        $primary = PlatformSettings::aiPrimary();
        AIProviderFactory::make()->chat([['role' => 'user', 'content' => 'hola']]);

        expect($primary->source)->toBe(PlatformSettings::SOURCE_ENV)
            ->and($primary->provider)->toBe('openai')
            ->and(PlatformSettings::ignoredPanelAiProvider())->toBe($provider)
            ->and(PlatformSettings::transcriptionApiKey())->toBe('sk-env-primary');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), $host) || $r->hasHeader('Authorization', 'Bearer ' . PS_AI_KEY));

        $this->actingAs(superAdmin());
        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->assertSee("El panel tiene guardado «{$provider}», que no está habilitado para el agente")
            ->callAction('test_ai_connection');
        Http::assertNotSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer ' . PS_AI_KEY));
    })->with([
        'grok' => ['grok', 'grok-3-mini', 'api.x.ai'],
        'gemini' => ['gemini', 'gemini-2.5-flash', 'generativelanguage.googleapis.com'],
    ]);
});

describe('secretos en respuestas y logs (ajustes finales)', function () {
    it('restablecer, guardar sin verificar y probar no exponen secretos', function () {
        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            $logs[] = $event->message . ' ' . json_encode($event->context);
        });

        panelWhatsApp();
        panelAi();
        $this->actingAs(superAdmin());

        Http::fake([
            'graph.facebook.com/*' => Http::response(['error' => ['message' => 'down ' . PS_TOKEN, 'code' => 2]], 503),
            'api.openai.com/*' => Http::response(['error' => ['message' => 'Incorrect API key provided: ' . PS_AI_KEY]], 401),
        ]);

        $page = Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->callAction('test_whatsapp_connection')
            ->callAction('test_ai_connection');
        $exposed = exposedState($page);

        $page->set('whatsapp.wa_access_token', 'EAAG-otro-token-secreto')
            ->call('saveWhatsApp')
            ->callAction('reset_ai_to_env')
            ->callAction('reset_whatsapp_to_env');
        $exposed .= exposedState($page);

        $status = Livewire::test(SystemStatusPage::class);
        $exposed .= exposedState($status);
        $exposed .= json_encode(PlatformSettingAudit::all()->toArray());

        foreach ([PS_TOKEN, PS_AI_KEY, 'EAAG-otro-token-secreto', TestCase::CENTRAL_ACCESS_TOKEN, 'sk-env-primary'] as $secret) {
            expect($exposed)->not->toContain($secret);

            foreach ($logs as $line) {
                expect($line)->not->toContain($secret);
            }
        }

        expect(PlatformSettingAudit::pluck('action')->all())->toBe(['updated', 'reset', 'reset']);
    });
});

/*
 * Respaldo de IA: solo proveedores habilitados (hoy solo OpenAI). Un
 * respaldo ausente o no habilitado queda deshabilitado, sin errores y sin
 * sustituirlo por otro proveedor.
 */
describe('proveedor de respaldo', function () {
    beforeEach(function () {
        // Cadena de estas pruebas: panel > AI_FALLBACK_* (sin AI_PRIMARY_*).
        config(['ai.agent.primary.api_key' => null]);
        $this->logs = [];
        Log::listen(function (MessageLogged $event) {
            $this->logs[] = $event->message . ' ' . json_encode($event->context);
        });
        panelAi();
    });

    it('un respaldo OpenAI completo se usa cuando el principal falla', function () {
        config(['ai.agent.fallback' => ['name' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'api_key' => 'sk-fallback-secret', 'model' => 'gpt-4o-mini', 'timeout' => 5]]);
        Http::fake(['api.openai.com/*' => fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer ' . PS_AI_KEY)
            ? Http::response('overloaded', 503)
            : Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'desde respaldo']]]])]);

        $response = AIProviderFactory::make()->chat([['role' => 'user', 'content' => 'hola']]);

        expect($response->content)->toBe('desde respaldo');
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer sk-fallback-secret') && $r['model'] === 'gpt-4o-mini');
    });

    it('un respaldo Grok o Gemini queda deshabilitado aunque tenga key, sin errores ni sustitución', function (array $fallback, string $host) {
        config(['ai.agent.fallback' => [...$fallback, 'api_key' => 'fallback-key-secret', 'timeout' => 5]]);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'ok']]]])]);

        $ai = AIProviderFactory::make();
        $ai->chat([['role' => 'user', 'content' => 'hola']]);

        expect($ai->name())->toBe('openai')
            ->and(PlatformSettings::fallbackAi())->toBeNull()
            ->and(collect($this->logs)->contains(fn ($l) => str_contains($l, 'AI_PROVIDER_NOT_ENABLED') && str_contains($l, '"role":"fallback"')))->toBeTrue();
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), $host) || $r->hasHeader('Authorization', 'Bearer fallback-key-secret'));
        foreach ($this->logs as $line) {
            expect($line)->not->toContain('fallback-key-secret');
        }
    })->with([
        'xai (valor antiguo por defecto)' => [['name' => 'xai', 'base_url' => 'https://api.x.ai/v1', 'model' => 'grok-3'], 'api.x.ai'],
        'grok' => [['name' => 'grok', 'base_url' => 'https://api.x.ai/v1', 'model' => 'grok-3'], 'api.x.ai'],
        'gemini' => [['name' => 'gemini', 'base_url' => 'https://generativelanguage.googleapis.com/v1beta/openai', 'model' => 'gemini-2.5-flash'], 'googleapis.com'],
        'openai apuntando a otro endpoint' => [['name' => 'openai', 'base_url' => 'https://api.x.ai/v1', 'model' => 'grok-3'], 'api.x.ai'],
    ]);

    it('si el principal falla y el respaldo no está habilitado, falla sin intentar otro proveedor', function () {
        config(['ai.agent.fallback' => ['name' => 'xai', 'base_url' => 'https://api.x.ai/v1', 'api_key' => 'xai-key', 'model' => 'grok-3']]);
        Http::fake(['*' => Http::response('overloaded', 503)]);

        expect(fn () => AIProviderFactory::make()->chat([['role' => 'user', 'content' => 'hola']]))
            ->toThrow(\App\Services\AI\Providers\AIProviderException::class);

        Http::assertSentCount(1);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.x.ai'));
    });

    it('sin respaldo configurado la cadena es solo el principal, sin avisos', function () {
        config(['ai.agent.fallback' => ['name' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'api_key' => null, 'model' => null]]);

        expect(AIProviderFactory::make()->name())->toBe('openai')
            ->and(collect($this->logs)->contains(fn ($l) => str_contains($l, 'AI_PROVIDER_NOT_ENABLED')))->toBeFalse();
    });

    it('un principal del .env no habilitado tampoco se usa (ni para transcribir)', function () {
        PlatformSettings::resetAi();
        config(['ai.agent.primary' => ['name' => 'xai', 'base_url' => 'https://api.x.ai/v1', 'api_key' => 'xai-primary', 'model' => 'grok-3', 'timeout' => 5]]);
        Http::fake();

        $ai = AIProviderFactory::make();

        expect(PlatformSettings::aiPrimary())->toBeNull()
            ->and(PlatformSettings::transcriptionApiKey())->toBeNull()
            ->and(fn () => $ai->chat([['role' => 'user', 'content' => 'hola']]))->toThrow(\App\Services\AI\Providers\AIProviderException::class);
        Http::assertNothingSent();
    });

    it('la página muestra el respaldo deshabilitado', function () {
        config(['ai.agent.fallback' => ['name' => 'xai', 'base_url' => 'https://api.x.ai/v1', 'api_key' => 'xai-key', 'model' => 'grok-3']]);
        $this->actingAs(superAdmin());

        Livewire::test(WhatsAppPlatformSettingsPage::class)
            ->assertSee('Respaldo (.env) deshabilitado: «xai» no está habilitado para el agente')
            ->assertDontSee('xai-key');
    });
});

it('current() crea y reutiliza SIEMPRE la fila id=1 aunque el autoincremento haya avanzado (no crea filas vacías nuevas)', function () {
    // Contador avanzado sin fila 1 (en MariaDB pasa al revertir transacciones).
    DB::table('whatsapp_platform_settings')->delete();
    DB::table('whatsapp_platform_settings')->insert(['id' => 9, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('whatsapp_platform_settings')->where('id', 9)->delete();
    WhatsAppPlatformSetting::flushCache();

    $settings = WhatsAppPlatformSetting::current();
    $settings->update(['workshop_payment_instructions' => 'Nequi 300']);
    WhatsAppPlatformSetting::flushCache();

    expect($settings->id)->toBe(WhatsAppPlatformSetting::ROW_ID)
        ->and(WhatsAppPlatformSetting::current()->workshop_payment_instructions)->toBe('Nequi 300')
        ->and(DB::table('whatsapp_platform_settings')->pluck('id')->all())->toBe([1]);
});

it('current() no toca una fila id=1 existente', function () {
    $existing = WhatsAppPlatformSetting::current();
    $existing->update(['wa_display_phone' => '+57 300 000 0000']);
    WhatsAppPlatformSetting::flushCache();

    expect(WhatsAppPlatformSetting::current()->wa_display_phone)->toBe('+57 300 000 0000')
        ->and(WhatsAppPlatformSetting::count())->toBe(1);
});
