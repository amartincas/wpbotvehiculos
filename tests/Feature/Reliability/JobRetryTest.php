<?php

/*
 * Reintentos de ProcessWhatsAppMessage sobre la cola `database` real (el
 * worker de Laravel decide si un job falla por intentos o por plazo).
 */

use App\Jobs\ProcessWhatsAppMessage;
use App\Services\AI\Providers\AIProviderInterface;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ScriptedAIProvider;

beforeEach(function () {
    config(['queue.default' => 'database', 'services.whatsapp.message_retry_minutes' => 30]);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);

    $this->phone = '573001112233';
});

function workQueueOnce(): void
{
    test()->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--stop-when-empty' => true]);
}

/** Simula otro mensaje del mismo contacto en proceso: toma el lock de WithoutOverlapping del job. */
function holdOverlapLock(ProcessWhatsAppMessage $job): \Illuminate\Contracts\Cache\Lock
{
    $lock = Cache::lock($job->middleware()[0]->getLockKey($job), 3600);
    expect($lock->get())->toBeTrue();

    return $lock;
}

function sentTexts(): array
{
    return Http::recorded(fn (HttpRequest $request) => str_ends_with($request->url(), '/messages')
        && ($request->data()['type'] ?? null) === 'text')
        ->map(fn ($pair) => $pair[0]->data()['text']['body'])
        ->all();
}

it('no define $tries: la espera la acota retryUntil(), no el número de intentos', function () {
    $job = new ProcessWhatsAppMessage($this->phone, 'hola', 'wamid.a');

    expect(property_exists($job, 'tries'))->toBeFalse()
        ->and($job->retryUntil()->getTimestamp())->toBe(now()->addMinutes(30)->getTimestamp());
});

it('atiende un mensaje que esperó más de tres veces por otro mensaje del mismo contacto', function () {
    app()->instance(AIProviderInterface::class, new ScriptedAIProvider('openai', ScriptedAIProvider::text('Respuesta al segundo mensaje')));

    $job = new ProcessWhatsAppMessage($this->phone, '¿y el segundo?', 'wamid.wait.1');
    $lock = holdOverlapLock($job);
    dispatch($job);

    // Cinco intentos bloqueados: con el antiguo $tries = 3 el tercero lo daba por fallido.
    foreach (range(1, 5) as $i) {
        workQueueOnce();
        $this->travel(6)->seconds();
    }

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(sentTexts())->toBe([]);

    $lock->release();
    workQueueOnce();

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(sentTexts())->toBe(['Respuesta al segundo mensaje']);
});

it('no espera indefinidamente: vencido el plazo, el job falla y queda en failed_jobs sin responder', function () {
    app()->instance(AIProviderInterface::class, new ScriptedAIProvider('openai'));

    $job = new ProcessWhatsAppMessage($this->phone, 'hola', 'wamid.expired.1');
    holdOverlapLock($job);
    dispatch($job);

    workQueueOnce();
    expect(DB::table('jobs')->count())->toBe(1);

    $this->travel(31)->minutes();
    workQueueOnce();

    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(sentTexts())->toBe([]);
});
