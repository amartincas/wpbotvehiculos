<?php

use App\Jobs\ProcessWhatsAppMessage;
use App\Livewire\WhatsAppChatCenter;
use App\Models\Conversation;
use App\Models\Store;
use App\Models\StoreManager;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Conversations\ConversationContext;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.out']]])]);

    $this->store = Store::factory()->subscribed()->create();
    $this->context = ConversationContext::workshop($this->store);
    $this->phone = '573001112233';
    WhatsAppMessage::create([...$this->context->attributes(), 'customer_phone' => $this->phone, 'role' => 'user', 'content' => 'hola']);

    $this->actingAs(User::factory()->create(['store_id' => $this->store->id]));
});

it('apagar y encender el bot desde el chat vive en la conversación del contexto del taller', function () {
    Livewire::test(WhatsAppChatCenter::class)
        ->call('selectConversation', $this->phone)
        ->set('botActive', false);

    expect(Conversation::where('context_key', $this->context->key())->where('customer_phone', $this->phone)->value('bot_active'))->toBeFalse();

    Livewire::test(WhatsAppChatCenter::class)
        ->call('selectConversation', $this->phone)
        ->assertSet('botActive', false)
        ->set('botActive', true);

    expect(Conversation::isBotActiveFor($this->context, $this->phone))->toBeTrue();
});

it('el job no responde con IA si la conversación tiene el bot apagado', function () {
    // El teléfono es personal del taller: su único contexto es ese taller.
    StoreManager::create(['store_id' => $this->store->id, 'phone' => $this->phone, 'name' => 'Mecánico', 'is_active' => true]);
    Conversation::setBotActive($this->context, $this->phone, false);
    auth()->logout();

    app()->call([new ProcessWhatsAppMessage($this->phone, 'revisión del carro', 'wamid.1'), 'handle']);

    Http::assertNothingSent();
    expect(WhatsAppMessage::where('content', 'revisión del carro')->where('context_key', $this->context->key())->exists())->toBeTrue();
});

it('un bot apagado en un contexto no afecta al mismo teléfono en otro', function () {
    $other = Store::factory()->create();
    Conversation::setBotActive($this->context, $this->phone, false);

    expect(Conversation::isBotActiveFor($this->context, $this->phone))->toBeFalse()
        ->and(Conversation::isBotActiveFor(ConversationContext::workshop($other), $this->phone))->toBeTrue()
        ->and(Conversation::isBotActiveFor(ConversationContext::owner(), $this->phone))->toBeTrue()
        ->and(Conversation::isBotActiveFor(ConversationContext::guest(), $this->phone))->toBeTrue();
});

it('enviar una plantilla aprobada a un número nuevo apaga el bot', function () {
    $template = WhatsAppTemplate::create(['name' => 'promo', 'body_preview' => 'Hola', 'language' => 'es_CO', 'meta_status' => WhatsAppTemplate::META_APPROVED]);

    Livewire::test(WhatsAppChatCenter::class)->call('sendTemplate', $template->id, [], '573009998877');

    expect(Conversation::isBotActiveFor($this->context, '573009998877'))->toBeFalse();
});

it('la plantilla de re-enganche enviada desde el chat reactiva el bot en la conversación', function () {
    $template = WhatsAppTemplate::create(['name' => 'reenganche', 'body_preview' => 'Hola', 'language' => 'es_CO', 'is_reengagement' => true, 'meta_status' => WhatsAppTemplate::META_APPROVED]);
    Conversation::setBotActive($this->context, $this->phone, false);

    Livewire::test(WhatsAppChatCenter::class)
        ->call('selectConversation', $this->phone)
        ->call('sendTemplate', $template->id);

    expect(Conversation::isBotActiveFor($this->context, $this->phone))->toBeTrue();
    Http::assertSent(fn ($request) => ($request->data()['type'] ?? null) === 'template'
        && $request->data()['template']['name'] === 'reenganche'
        && str_contains($request->url(), '/' . \Tests\TestCase::CENTRAL_PHONE_NUMBER_ID . '/messages'));
});
