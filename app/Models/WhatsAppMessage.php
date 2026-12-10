<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Services\Conversations\ConversationContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Mensaje de una conversación. context_key separa el historial por contexto:
 * la IA de un taller nunca recibe mensajes de otro contexto.
 */
class WhatsAppMessage extends Model
{
    use BelongsToStore;

    protected $table = 'whatsapp_messages';

    protected $fillable = [
        'store_id',
        'context_type',
        'context_key',
        'customer_phone',
        'role',
        'content',
        'wamid',
        'delivery_status',
        'delivery_error',
    ];

    protected static function booted(): void
    {
        $syncKey = function (WhatsAppMessage $message) {
            if ($message->context_type === ConversationContext::WORKSHOP) {
                $message->context_key = "store:{$message->store_id}";
            }
        };

        static::creating($syncKey);
        static::updating($syncKey);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function scopeInContext(Builder $query, ConversationContext $context, string $phone): Builder
    {
        return $query->where('customer_phone', $phone)->where('context_key', $context->key());
    }
}
