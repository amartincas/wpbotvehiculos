<?php

use App\Jobs\ProcessWhatsAppMessage;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config([
        'services.whatsapp.app_secret' => TEST_META_APP_SECRET,
        'services.whatsapp.verify_token' => TEST_META_VERIFY_TOKEN,
    ]);
    Queue::fake();
});

describe('GET verificación de Meta', function () {
    it('devuelve el challenge con el verify token global correcto', function () {
        $this->get('/api/whatsapp/webhook?hub.mode=subscribe&hub.challenge=12345&hub.verify_token=' . TEST_META_VERIFY_TOKEN)
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertSee('12345');
    });

    it('rechaza un verify token incorrecto', function () {
        $this->get('/api/whatsapp/webhook?hub.mode=subscribe&hub.challenge=12345&hub.verify_token=otro')
            ->assertForbidden();
    });

    it('rechaza todo si el verify token no está configurado', function () {
        config(['services.whatsapp.verify_token' => null]);

        $this->get('/api/whatsapp/webhook?hub.mode=subscribe&hub.challenge=12345&hub.verify_token=')
            ->assertForbidden();
    });
});

describe('POST firma X-Hub-Signature-256', function () {
    it('acepta un payload con firma válida', function () {

        postMetaWebhook(metaPayload(metaChange(TEST_CENTRAL_PNID, [metaTextMessage('573001112233', 'hola')])))
            ->assertOk();

        Queue::assertPushed(ProcessWhatsAppMessage::class, 1);
    });

    it('rechaza con 403 una firma inválida y no procesa nada', function () {

        postMetaWebhook(
            metaPayload(metaChange(TEST_CENTRAL_PNID, [metaTextMessage('573001112233', 'hola')])),
            'sha256=' . str_repeat('0', 64)
        )->assertForbidden();

        Queue::assertNothingPushed();
        expect(\App\Models\Conversation::count())->toBe(0);
    });

    it('rechaza con 403 una firma calculada con otro secreto', function () {
        $payload = metaPayload(metaChange(TEST_CENTRAL_PNID, [metaTextMessage('573001112233', 'hola')]));

        postMetaWebhook($payload, metaSignature(json_encode($payload), 'otro-secreto'))
            ->assertForbidden();

        Queue::assertNothingPushed();
    });

    it('rechaza con 403 si falta el header de firma', function () {
        $this->postJson('/api/whatsapp/webhook', metaPayload())->assertForbidden();
    });

    it('rechaza con 403 si el body fue alterado después de firmar', function () {
        $original = json_encode(metaPayload(metaChange(TEST_CENTRAL_PNID, [metaTextMessage('573001112233', 'hola')])));
        $tampered = str_replace('hola', 'chao', $original);

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => metaSignature($original),
        ], $tampered)->assertForbidden();

        Queue::assertNothingPushed();
    });

    it('falla cerrado (403) si META_APP_SECRET no está configurado', function () {
        config(['services.whatsapp.app_secret' => null]);

        postMetaWebhook(metaPayload(), metaSignature(json_encode(metaPayload()), ''))
            ->assertForbidden();
    });
});
