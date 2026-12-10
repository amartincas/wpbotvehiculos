<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Services\Conversations\ConversationContext;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Conversación de un teléfono en UN contexto (taller concreto, propietario
 * o contacto sin registro): única por (customer_phone, context_key). Guarda
 * el estado del bot (intervención humana); no es fuente de roles ni permisos.
 *
 * Con BelongsToStore, un usuario de taller solo ve las conversaciones del
 * contexto de su taller; las de propietario/sin registro (store_id NULL)
 * solo las ve el superadmin.
 */
#[Fillable([
    'store_id',
    'context_type',
    'context_key',
    'customer_phone',
    'last_session_at',
    'bot_active',
])]
class Conversation extends Model
{
    use BelongsToStore, HasFactory;

    /** Igual al default de la columna: una conversación recién creada tiene el bot activo. */
    protected $attributes = ['bot_active' => true];

    protected function casts(): array
    {
        return [
            'last_session_at' => 'datetime',
            'bot_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Después del aislamiento por store (que puede fijar store_id): la
        // clave de un contexto de taller siempre corresponde a su store_id.
        $syncKey = function (Conversation $conversation) {
            if ($conversation->context_type === ConversationContext::WORKSHOP) {
                $conversation->context_key = "store:{$conversation->store_id}";
            }
        };

        static::creating($syncKey);
        static::updating($syncKey);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * Conversación del teléfono en el contexto, creada si no existe.
     * createOrFirst + índice único: webhooks/jobs simultáneos no la duplican.
     */
    public static function forContext(ConversationContext $context, string $phone): self
    {
        return static::createOrFirst(
            ['customer_phone' => $phone, 'context_key' => $context->key()],
            [...$context->attributes(), 'last_session_at' => now()],
        );
    }

    /** ¿El bot responde en este contexto? Sin conversación, está activo. */
    public static function isBotActiveFor(ConversationContext $context, string $phone): bool
    {
        return static::query()
            ->where('customer_phone', $phone)
            ->where('context_key', $context->key())
            ->value('bot_active') ?? true;
    }

    /** Activa/desactiva el bot para el teléfono en el contexto (intervención humana). */
    public static function setBotActive(ConversationContext $context, string $phone, bool $active): self
    {
        $conversation = static::forContext($context, $phone);
        $conversation->update(['bot_active' => $active]);

        return $conversation;
    }
}
