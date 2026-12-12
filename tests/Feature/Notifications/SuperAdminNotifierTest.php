<?php

use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\Conversations\ConversationContext;
use App\Services\Notifications\SuperAdminNotifier;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['services.whatsapp.app_secret' => TEST_META_APP_SECRET, 'services.whatsapp.graph_version' => 'v20.0']);
    Queue::fake();
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.alert']]])]);
});

function trackedMessage(string $wamid = 'wamid.failed.1', string $content = 'Tu mantenimiento está listo'): WhatsAppMessage
{
    return WhatsAppMessage::create([
        ...ConversationContext::guest()->attributes(),
        'customer_phone' => '573001112233',
        'role' => 'assistant',
        'content' => $content,
        'wamid' => $wamid,
    ]);
}

function postFailedStatus(string $wamid, array $errors): void
{
    postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [], [[
        'id' => $wamid,
        'status' => 'failed',
        'timestamp' => (string) now()->timestamp,
        'recipient_id' => '573001112233',
        'errors' => $errors,
    ]])))->assertOk();
}

/** Textos enviados por Graph a $phone. */
function alertsSentTo(string $phone): array
{
    return Http::recorded()
        ->filter(fn ($pair) => ($pair[0]['to'] ?? null) === $phone)
        ->map(fn ($pair) => $pair[0]['text']['body'] ?? null)
        ->values()
        ->all();
}

describe('alerta de mensaje no entregado (comportamiento preservado)', function () {
    it('avisa a cada superadmin con WhatsApp con el mismo texto y registra DELIVERY_ALERT', function () {
        Log::spy();
        $a = User::factory()->create(['is_super_admin' => true, 'whatsapp' => '573008880001']);
        $b = User::factory()->create(['is_super_admin' => true, 'whatsapp' => '573008880002']);
        User::factory()->create(['is_super_admin' => true, 'whatsapp' => null]);
        User::factory()->create(['is_super_admin' => false, 'whatsapp' => '573008880003']);
        $message = trackedMessage();

        postFailedStatus('wamid.failed.1', [['code' => 131026, 'title' => 'Message undeliverable']]);

        $expected = "⚠️ *Mensaje de WhatsApp NO entregado*\n"
            . "Contexto: guest\n"
            . "Para: 573001112233\n"
            . "Contenido: \"Tu mantenimiento está listo\"\n"
            . 'Motivo (Meta): Message undeliverable';

        expect(alertsSentTo('573008880001'))->toBe([$expected])
            ->and(alertsSentTo('573008880002'))->toBe([$expected])
            ->and(alertsSentTo('573008880003'))->toBe([])
            ->and($message->fresh()->delivery_status)->toBe('failed');

        Log::shouldHaveReceived('info')->with('DELIVERY_ALERT: Superadmins notificados de mensaje fallido', Mockery::on(
            fn (array $ctx) => $ctx['message_id'] === $message->id
                && $ctx['context'] === 'guest'
                && $ctx['reason'] === 'Message undeliverable'
                && $ctx['alerted_admins'] === [$a->id, $b->id]
        ))->once();
    });

    it('solo alerta la primera vez que el mismo mensaje falla', function () {
        User::factory()->create(['is_super_admin' => true, 'whatsapp' => '573008880001']);
        trackedMessage();

        postFailedStatus('wamid.failed.1', [['title' => 'Message undeliverable']]);
        postFailedStatus('wamid.failed.1', [['title' => 'Message undeliverable']]);

        expect(alertsSentTo('573008880001'))->toHaveCount(1);
    });

    it('sin superadmins con WhatsApp no envía nada ni registra DELIVERY_ALERT', function () {
        Log::spy();
        User::factory()->create(['is_super_admin' => true, 'whatsapp' => null]);
        trackedMessage();

        postFailedStatus('wamid.failed.1', [['title' => 'Message undeliverable']]);

        Http::assertNothingSent();
        Log::shouldNotHaveReceived('info', ['DELIVERY_ALERT: Superadmins notificados de mensaje fallido', Mockery::any()]);
    });

    it('motivo: título, si no mensaje, si no «Motivo desconocido»; vista previa recortada a 100', function () {
        $notifier = app(SuperAdminNotifier::class);
        User::factory()->create(['is_super_admin' => true, 'whatsapp' => '573008880001']);
        $long = trackedMessage('wamid.long', str_repeat('a', 150));

        $notifier->deliveryFailure($long, [['message' => 'Solo mensaje']]);
        $notifier->deliveryFailure($long, [[]]);

        $sent = alertsSentTo('573008880001');
        expect($sent[0])->toContain('Motivo (Meta): Solo mensaje')
            ->and($sent[0])->toContain('Contenido: "' . str_repeat('a', 99) . '…"')
            ->and($sent[1])->toContain('Motivo (Meta): Motivo desconocido');
    });
});

describe('notify()', function () {
    it('devuelve los destinatarios y no se interrumpe si un envío falla', function () {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'boom']], 500)]);
        User::factory()->create(['is_super_admin' => true, 'whatsapp' => '573008880001']);
        User::factory()->create(['is_super_admin' => true, 'whatsapp' => '573008880002']);

        $recipients = app(SuperAdminNotifier::class)->notify('Prueba');

        expect($recipients->pluck('whatsapp')->sort()->values()->all())->toBe(['573008880001', '573008880002'])
            ->and(alertsSentTo('573008880001'))->not->toBe([])
            ->and(alertsSentTo('573008880002'))->not->toBe([]);
    });

    it('sin superadmins devuelve una colección vacía', function () {
        expect(app(SuperAdminNotifier::class)->notify('Prueba'))->toBeEmpty();
        Http::assertNothingSent();
    });
});
