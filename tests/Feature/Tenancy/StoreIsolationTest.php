<?php

use App\Models\Conversation;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\Conversations\ConversationContext;

beforeEach(function () {
    $this->storeA = Store::factory()->create();
    $this->storeB = Store::factory()->create();
    $this->phone = '573001112233';

    // El mismo teléfono conversa con A, con B, como propietario y como contacto sin registro.
    $contexts = [
        ConversationContext::workshop($this->storeA),
        ConversationContext::workshop($this->storeB),
        ConversationContext::owner(),
        ConversationContext::guest(),
    ];

    foreach ($contexts as $context) {
        Conversation::forContext($context, $this->phone);
        WhatsAppMessage::create([...$context->attributes(), 'customer_phone' => $this->phone, 'role' => 'user', 'content' => 'hola ' . $context->key()]);
    }

    $this->userA = User::factory()->create(['store_id' => $this->storeA->id]);
});

it('un usuario de taller solo ve el contexto de su taller (ni otros talleres, ni propietario, ni sin registro)', function () {
    $this->actingAs($this->userA);

    foreach ([Conversation::class, WhatsAppMessage::class] as $model) {
        expect($model::pluck('context_key')->unique()->values()->all())->toBe(["store:{$this->storeA->id}"]);
    }

    expect(Conversation::find(Conversation::withoutGlobalScopes()->where('store_id', $this->storeB->id)->value('id')))->toBeNull()
        ->and(WhatsAppMessage::where('context_key', 'owner')->exists())->toBeFalse();
});

it('el superadmin ve todos los contextos', function () {
    $this->actingAs(User::factory()->create(['is_super_admin' => true]));

    expect(Conversation::count())->toBe(4)
        ->and(WhatsAppMessage::count())->toBe(4);
});

it('sin usuario autenticado (webhook/jobs) no aplica filtro y se usa el contexto explícito', function () {
    expect(Conversation::count())->toBe(4)
        ->and(Conversation::where('context_key', "store:{$this->storeB->id}")->count())->toBe(1);
});

it('un usuario no puede crear registros en otro taller aunque envíe otro store_id', function () {
    $this->actingAs($this->userA);

    $message = WhatsAppMessage::create([...ConversationContext::workshop($this->storeB)->attributes(), 'customer_phone' => '573009990000', 'role' => 'assistant', 'content' => 'intruso']);

    // El aislamiento fija el store del usuario y la clave de contexto se sincroniza con él.
    expect($message->store_id)->toBe($this->storeA->id)
        ->and($message->context_key)->toBe("store:{$this->storeA->id}");
});

it('un usuario no puede mover un registro propio a otro taller', function () {
    $this->actingAs($this->userA);

    $conversation = Conversation::firstOrFail();
    $conversation->update(['store_id' => $this->storeB->id]);

    expect($conversation->fresh()->store_id)->toBe($this->storeA->id)
        ->and($conversation->fresh()->context_key)->toBe("store:{$this->storeA->id}");
});

it('un usuario sin store y sin superadmin no ve nada', function () {
    $this->actingAs(User::factory()->create(['store_id' => null]));

    expect(Conversation::count())->toBe(0)
        ->and(WhatsAppMessage::count())->toBe(0);
});

it('el superadmin con store propio administra registros de cualquier taller', function () {
    $this->actingAs(User::factory()->create(['is_super_admin' => true, 'store_id' => $this->storeA->id]));

    $created = WhatsAppMessage::create([...ConversationContext::workshop($this->storeB)->attributes(), 'customer_phone' => '573009990000', 'role' => 'assistant', 'content' => 'de_b']);
    expect($created->fresh()->store_id)->toBe($this->storeB->id)
        ->and($created->fresh()->context_key)->toBe("store:{$this->storeB->id}");

    $conversationB = Conversation::where('store_id', $this->storeB->id)->firstOrFail();
    $conversationB->update(['bot_active' => false]);
    expect($conversationB->fresh()->bot_active)->toBeFalse();

    $conversationB->delete();
    expect(Conversation::withoutGlobalScopes()->whereKey($conversationB->id)->exists())->toBeFalse();
});
