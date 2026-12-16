<?php

/*
 * Límite de consumo de IA por contacto. El webhook acepta y encola todos los
 * mensajes (respuesta 200 a Meta); el job atiende hasta el cupo del contacto
 * y difiere el resto en la cola hasta que haya cupo: nada se descarta ni se
 * duplica.
 */

use App\Models\WhatsAppMessage;
use App\Services\AI\Providers\AIProviderInterface;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScriptedAIProvider;

beforeEach(function () {
    config([
        'queue.default' => 'database',
        'services.whatsapp.app_secret' => TEST_META_APP_SECRET,
        'services.whatsapp.contact_rate_limit_max' => 2,
        'services.whatsapp.contact_rate_limit_minutes' => 1,
    ]);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);

    $this->provider = new ScriptedAIProvider('openai', ...array_map(
        fn (int $i) => ScriptedAIProvider::text("Respuesta {$i}"),
        range(1, 10),
    ));
    app()->instance(AIProviderInterface::class, $this->provider);
});

function drainAvailableJobs(): void
{
    // --memory alto: en la batería completa el proceso de PHPUnit ya supera
    // los 128 MB por defecto y el worker se detendría tras el primer job.
    test()->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 2048]);
}

function repliesSentTo(string $phone): array
{
    return Http::recorded(fn (HttpRequest $request) => str_ends_with($request->url(), '/messages')
        && ($request->data()['to'] ?? null) === $phone)
        ->map(fn ($pair) => $pair[0]->data()['text']['body'] ?? null)
        ->all();
}

it('acepta un POST con varios mensajes del mismo contacto, atiende el cupo y difiere el resto sin perderlo', function () {
    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [
        metaTextMessage('573001112233', 'uno', 'wamid.rl.1'),
        metaTextMessage('573001112233', 'dos', 'wamid.rl.2'),
        metaTextMessage('573001112233', 'tres', 'wamid.rl.3'),
    ])))->assertOk();

    expect(DB::table('jobs')->count())->toBe(3);

    drainAvailableJobs();

    // Cupo de 2: dos atendidos por la IA, el tercero diferido (sigue en la cola, no fallido).
    expect($this->provider->calls)->toHaveCount(2)
        ->and(repliesSentTo('573001112233'))->toHaveCount(2)
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->value('available_at'))->toBeGreaterThan(now()->getTimestamp())
        ->and(DB::table('failed_jobs')->count())->toBe(0);

    $this->travel(61)->seconds();
    drainAvailableJobs();

    expect($this->provider->calls)->toHaveCount(3)
        ->and(repliesSentTo('573001112233'))->toBe(['Respuesta 1', 'Respuesta 2', 'Respuesta 3'])
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(WhatsAppMessage::where('customer_phone', '573001112233')->where('role', 'user')->pluck('content')->all())
        ->toBe(['uno', 'dos', 'tres']);
});

it('aplica el límite a cada contacto por separado dentro del mismo POST', function () {
    config(['services.whatsapp.contact_rate_limit_max' => 1]);

    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [
        metaTextMessage('573001112233', 'A1', 'wamid.a.1'),
        metaTextMessage('573004445566', 'B1', 'wamid.b.1'),
        metaTextMessage('573001112233', 'A2', 'wamid.a.2'),
        metaTextMessage('573004445566', 'B2', 'wamid.b.2'),
    ])))->assertOk();

    drainAvailableJobs();

    // Un mensaje atendido por contacto; el segundo de cada uno, diferido.
    expect($this->provider->calls)->toHaveCount(2)
        ->and(repliesSentTo('573001112233'))->toHaveCount(1)
        ->and(repliesSentTo('573004445566'))->toHaveCount(1)
        ->and(DB::table('jobs')->count())->toBe(2);

    $this->travel(61)->seconds();
    drainAvailableJobs();

    expect($this->provider->calls)->toHaveCount(4)
        ->and(repliesSentTo('573001112233'))->toHaveCount(2)
        ->and(repliesSentTo('573004445566'))->toHaveCount(2)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('no duplica: un reintento de Meta del mismo POST no encola de nuevo los mensajes diferidos', function () {
    $payload = metaPayload(metaChange(TEST_CENTRAL_PNID, [
        metaTextMessage('573001112233', 'uno', 'wamid.dup.1'),
        metaTextMessage('573001112233', 'dos', 'wamid.dup.2'),
        metaTextMessage('573001112233', 'tres', 'wamid.dup.3'),
    ]));

    postMetaWebhook($payload)->assertOk();
    drainAvailableJobs();
    postMetaWebhook($payload)->assertOk();

    expect(DB::table('jobs')->count())->toBe(1);

    $this->travel(61)->seconds();
    drainAvailableJobs();

    expect($this->provider->calls)->toHaveCount(3)
        ->and(repliesSentTo('573001112233'))->toHaveCount(3);
});

it('no cuenta los avisos de estado de entrega en el límite', function () {
    $statuses = array_map(fn (int $i) => [
        'id' => "wamid.status.{$i}", 'status' => 'delivered', 'timestamp' => (string) now()->timestamp, 'recipient_id' => '573001112233',
    ], range(1, 5));

    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [], $statuses)))->assertOk();
    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [
        metaTextMessage('573001112233', 'hola', 'wamid.after.status'),
    ])))->assertOk();

    drainAvailableJobs();

    expect($this->provider->calls)->toHaveCount(1)
        ->and(repliesSentTo('573001112233'))->toHaveCount(1)
        ->and(DB::table('jobs')->count())->toBe(0);
});
