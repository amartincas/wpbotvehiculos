<?php

/*
 * Cliente de la Cloud API con las credenciales del número CENTRAL
 * (config/.env). Las columnas stores.wa_* son heredadas y no se usan.
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Models\Store;
use App\Models\WhatsAppMessage;
use App\Services\AI\Providers\AIProviderInterface;
use App\Services\WhatsAppService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScriptedAIProvider;
use Tests\TestCase;

const CENTRAL_URL = 'https://graph.facebook.com/v21.0/' . TestCase::CENTRAL_PHONE_NUMBER_ID . '/messages';

beforeEach(function () {
    config(['services.whatsapp.graph_version' => 'v21.0']);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);
});

function sentWithCentralCredentials(HttpRequest $request): bool
{
    return $request->url() === CENTRAL_URL
        && $request->hasHeader('Authorization', 'Bearer ' . TestCase::CENTRAL_ACCESS_TOKEN);
}

it('envía texto con el phone_number_id y el token del número central', function () {
    // Un taller con credenciales heredadas no cambia el número de envío.
    Store::factory()->create(['wa_phone_number_id' => 'pnid_heredado', 'wa_access_token' => 'token-heredado']);

    expect(WhatsAppService::sendMessage('573001112233', 'hola'))->toBeTrue();

    Http::assertSent(fn (HttpRequest $request) => sentWithCentralCredentials($request) && $request['text']['body'] === 'hola');
    Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), 'pnid_heredado')
        || $request->hasHeader('Authorization', 'Bearer token-heredado'));
});

it('envía plantillas con la configuración central', function () {
    WhatsAppService::sendTemplateMessage('573001112233', 'aviso_trabajo', 'es_CO', ['ABC123']);

    Http::assertSent(fn (HttpRequest $request) => sentWithCentralCredentials($request)
        && $request['type'] === 'template'
        && $request['template']['name'] === 'aviso_trabajo'
        && $request['template']['components'][0]['parameters'][0]['text'] === 'ABC123');
});

it('envía botones de respuesta con id y título', function () {
    WhatsAppService::sendButtons('573001112233', '¿Cómo quieres continuar?', ['ctx:owner' => 'Mis vehículos', 'ctx:store:1' => 'Taller A']);

    Http::assertSent(fn (HttpRequest $request) => sentWithCentralCredentials($request)
        && $request['interactive']['type'] === 'button'
        && $request['interactive']['action']['buttons'][0]['reply'] === ['id' => 'ctx:owner', 'title' => 'Mis vehículos']
        && count($request['interactive']['action']['buttons']) === 2);
});

it('envía listas y lleva el título largo completo a la descripción', function () {
    $long = 'Taller: Servicio Automotriz del Norte';

    WhatsAppService::sendList('573001112233', 'Elige', 'Ver opciones', ['ctx:store:1' => $long, 'ctx:owner' => 'Mis vehículos']);

    Http::assertSent(function (HttpRequest $request) use ($long) {
        $rows = $request['interactive']['action']['sections'][0]['rows'];

        return sentWithCentralCredentials($request)
            && $request['interactive']['type'] === 'list'
            && $rows[0]['id'] === 'ctx:store:1'
            && mb_strlen($rows[0]['title']) <= WhatsAppService::MAX_ROW_TITLE
            && $rows[0]['description'] === $long
            && !isset($rows[1]['description']);
    });
});

it('rechaza más botones o filas de los que permite la Cloud API', function () {
    expect(fn () => WhatsAppService::sendButtons('573001112233', 'x', ['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => WhatsAppService::sendList('573001112233', 'x', 'y', []))
        ->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

it('no llama a Meta si el número central no está configurado', function () {
    config(['services.whatsapp.access_token' => null]);

    expect(WhatsAppService::sendMessage('573001112233', 'hola'))->toBeFalse()
        ->and(WhatsAppService::sendTemplateMessage('573001112233', 't', 'es_CO'))->toBeFalse()
        ->and(WhatsAppService::downloadMedia('media-1'))->toBeNull()
        ->and(WhatsAppService::checkCredentials(\App\Services\Platform\PlatformSettings::whatsapp())->ok())->toBeFalse();

    Http::assertNothingSent();
});

it('el token heredado de stores sigue cifrado y no se serializa', function () {
    $store = Store::factory()->create(['wa_access_token' => 'token-A']);
    $raw = \Illuminate\Support\Facades\DB::table('stores')->where('id', $store->id)->value('wa_access_token');

    expect($raw)->not->toBe('token-A')
        ->and(decrypt($raw, false))->toBe('token-A')
        ->and($store->fresh()->toArray())->not->toHaveKey('wa_access_token');
});

it('la respuesta de la IA se envía solo como texto: no hay envío de imágenes por etiquetas', function () {
    app()->instance(AIProviderInterface::class, new ScriptedAIProvider('openai', ScriptedAIProvider::text('Mira [IMG: 1]')));

    app()->call([new ProcessWhatsAppMessage('573001112233', 'hola', 'wamid.img'), 'handle']);

    Http::assertSent(fn (HttpRequest $request) => ($request['type'] ?? null) === 'text'
        && $request['text']['body'] === 'Mira [IMG: 1]');
    Http::assertNotSent(fn (HttpRequest $request) => ($request['type'] ?? null) === 'image');
});

describe('job ProcessWhatsAppMessage', function () {
    it('serializa por teléfono, en todos sus contextos (WithoutOverlapping)', function () {
        $job = new ProcessWhatsAppMessage('573001112233', 'hola', 'wamid.1');
        $middleware = $job->middleware();

        expect($middleware)->toHaveCount(1)
            ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class)
            ->and($middleware[0]->key)->toBe('whatsapp-message:573001112233');
    });

    it('responde por el número central, sin depender de un usuario autenticado', function () {
        // Sin IA configurada el job responde con el mensaje de fallback.
        config(['ai.agent.primary.api_key' => null, 'ai.agent.fallback.api_key' => null]);

        app()->call([new ProcessWhatsAppMessage('573001112233', 'hola', 'wamid.1'), 'handle']);

        Http::assertSent(fn (HttpRequest $request) => sentWithCentralCredentials($request));
        // Contacto sin registro: mensaje + respuesta de fallback en el contexto guest.
        expect(WhatsAppMessage::where('context_key', 'guest')->count())->toBe(2)
            ->and(WhatsAppMessage::whereNotNull('store_id')->count())->toBe(0);
    });
});

it('conserva los saltos de línea del texto (listas y resúmenes)', function () {
    $clean = WhatsAppService::normalizeReplyText("Resumen:\n- Cambio de aceite   $85.000\n\n\n\nTotal: $85.000  ");

    expect($clean)->toBe("Resumen:\n- Cambio de aceite $85.000\n\nTotal: $85.000");
});
