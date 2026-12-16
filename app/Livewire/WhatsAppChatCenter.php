<?php

namespace App\Livewire;

use App\Models\Conversation;
use App\Models\Store;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Conversations\ConversationContext;
use App\Support\Phone;
use App\Services\WhatsAppService;
use App\Services\WhatsAppStatusTracker;
use Livewire\Attributes\On;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Filament\Notifications\Notification;
use Livewire\Component;

class WhatsAppChatCenter extends Component
{
    // Public properties that Livewire maintains between cycles
    public $conversations = [];
    public $messages = [];
    public ?string $selectedPhone = null;
    public ?int $selectedConversationId = null;
    public bool $botActive = true;
    public string $newMessage = ''; // For text input field
    public ?int $filterStoreId = null; // For superuser store filtering
    public $stores = []; // Available stores for superuser filter
    public $whatsappTemplates = [];    // List templates
    public array $messageStatuses = []; // Cache of message status values for rendering

    public function mount()
    {
        $this->loadConversations();
        
        // If superuser, load all stores for the filter dropdown
        if (Auth::user()?->is_super_admin) {
            $this->stores = Store::all();
        }
    }

    public function render()
    {
        // Reload conversations on each render to prevent them from disappearing
        $this->loadConversations();

        return view('livewire.whats-app-chat-center');
    }

    /**
     * Load all conversations (unique customer phones) and messages for selected conversation
     * CRITICAL: Must filter by store_id for multi-tenant safety
     * EXCEPTION: Superusers see all stores (or filtered by $filterStoreId)
     * ORDERS by most recent message for each conversation (newest first)
     */
    public function loadConversations()
    {
        try {
            $isSuperAdmin = Auth::user()?->is_super_admin ?? false;
            
            // Determine which store(s) to query
            if ($isSuperAdmin && $this->filterStoreId) {
                // Superuser with filter applied
                $storeId = $this->filterStoreId;
            } elseif (!$isSuperAdmin) {
                // Regular user - must use their store_id
                $storeId = Auth::user()?->store_id;
                
                if (!$storeId) {
                    Log::warning('loadConversations: store_id is null for non-admin user', [
                        'user_id' => Auth::id(),
                        'user_email' => Auth::user()?->email,
                    ]);
                    $this->conversations = [];
                    return;
                }
            } else {
                // Superuser without filter - see all
                $storeId = null;
            }

            // 1. Load conversations with the date of the last message
            $query = WhatsAppMessage::query();
            
            // Apply store filter if needed
            if ($storeId) {
                $query->where('store_id', $storeId);
            }
            
            $this->conversations = $query
                ->select('customer_phone')
                ->selectRaw('MAX(created_at) as last_message_at')
                ->groupBy('customer_phone')
                ->orderBy('last_message_at', 'DESC')
                ->get();

            Log::debug('loadConversations: Retrieved conversations', [
                'is_super_admin' => $isSuperAdmin,
                'store_id' => $storeId,
                'filter_store_id' => $this->filterStoreId,
                'count' => count($this->conversations),
            ]);

            // 2. If a phone is selected, load its messages
            if ($this->selectedPhone) {
                $messageQuery = WhatsAppMessage::query()
                    ->where('customer_phone', (string) $this->selectedPhone);
                
                // Apply store filter if needed
                if ($storeId) {
                    $messageQuery->where('store_id', $storeId);
                }
                
                $queryMessages = $messageQuery
                    ->orderBy('created_at', 'asc')
                    ->get();
                
                // Comparar por IDs, no solo por cantidad — dos conversaciones
                // distintas pueden tener la misma cantidad de mensajes por
                // coincidencia, y comparar solo el conteo dejaba pegados los
                // mensajes de la conversación anterior al cambiar de chat.
                $newIds = $queryMessages->pluck('id')->all();
                $currentIds = collect($this->messages)->pluck('id')->all();

                if ($newIds !== $currentIds) {
                    $this->messages = $queryMessages;
                    $this->dispatch('scroll-down');

                    Log::debug('loadConversations: Messages updated', [
                        'customer_phone' => $this->selectedPhone,
                        'message_count' => count($queryMessages),
                    ]);
                }
            }
        } catch (\Exception $e) {
            Log::error('loadConversations Error: ' . $e->getMessage(), [
                'user_id' => Auth::id(),
                'is_super_admin' => Auth::user()?->is_super_admin,
                'store_id' => Auth::user()?->store_id,
                'filter_store_id' => $this->filterStoreId,
                'selected_phone' => $this->selectedPhone,
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    public function getMessageStatuses(): void
    {
        $statuses = [];

        // delivery_status (base de datos) es la fuente de verdad: se relee en
        // cada actualización (la lista solo se recarga si cambian los ids). La
        // caché solo se usa cuando la columna aún no tiene estado.
        $ids = collect($this->messages)->pluck('id')->all();
        $persisted = $ids === [] ? collect() : WhatsAppMessage::whereIn('id', $ids)->whereNotNull('delivery_status')->pluck('delivery_status', 'id');

        foreach ($this->messages as $message) {
            $status = $persisted[$message->id] ?? WhatsAppStatusTracker::getStatusForMessage($message->id);
            if ($status) {
                $statuses[$message->id] = $status;
            }
        }

        $this->messageStatuses = $statuses;
    }

    /**
     * Select a conversation and load its details
     * Fetches bot_active status from the conversation (never from orders)
     * For superusers, determine the store_id of the conversation
     */
    public function selectConversation(string $phone): void
    {
        $this->selectedPhone = (string) $phone;
        $this->loadConversations(); // Force message load
        $this->getMessageStatuses();

        $storeId = $this->resolveStoreIdForPhone((string) $phone);

        if ($storeId) {
            // Store selected conversation id if one exists
            $conversation = Conversation::query()
                ->where('customer_phone', (string) $phone)
                ->where('context_key', ConversationContext::workshop($storeId)->key())
                ->first();

            $this->selectedConversationId = $conversation?->id;
            // bot_active vive en la conversación; activo si aún no existe.
            $this->botActive = $conversation?->bot_active ?? true;
            // Plantillas de la plataforma (número central) aprobadas por Meta.
            $this->whatsappTemplates = WhatsAppTemplate::approved()->get();
        } else {
            $this->selectedConversationId = null;
        }

        // Important for JavaScript
        $this->loadConversations();
        $this->dispatch('scroll-down');
    }

    /**
     * Send manual message to customer
     * Saves to database and sends via WhatsAppService
     * 
     * IMPORTANT: Human operator messages are saved with role='assistant' (not 'user').
     * This ensures that when the bot re-enables, it can see and maintain context
     * from everything the human operator said during the intervention period.
     * 
     * Message flow:
     * 1. Operator types message → Saved to DB with role='assistant'
     * 2. Message sent to customer via WhatsApp API
     * 3. Customer replies → ProcessWhatsAppMessage job fetches history
     * 4. History includes operator's previous messages (role='assistant')
     * 5. AI engine receives full context including what operator said
     * 6. Bot continues conversation with full context awareness
     */
    public function sendMessage(): void
    {
        if (empty(trim($this->newMessage)) || !$this->selectedPhone) {
            return;
        }

        // Determine store_id for this message
        $storeId = $this->resolveStoreIdForPhone($this->selectedPhone);

        if (!$storeId) {
            Log::warning('sendMessage: No store_id available');
            $this->notifyAmbiguousStore();
            return;
        }

        try {
            // 1. Save message to database (sent by operator)
            // CRITICAL: role='assistant' ensures bot maintains context when re-enabled
            $chatMessage = WhatsAppMessage::create([
                ...ConversationContext::workshop($storeId)->attributes(),
                'customer_phone' => $this->selectedPhone,
                'content' => $this->newMessage,
                'role' => 'assistant', // ← Operator message treated as 'assistant' for AI context
            ]);

            // 2. Envío por el número central
            WhatsAppService::sendMessage($this->selectedPhone, $this->newMessage, $chatMessage->id);

            Log::info('Manual message sent via WhatsApp', [
                'store_id' => $storeId,
                'message_length' => mb_strlen($this->newMessage),
            ]);

            // 3. Clear input and refresh
            $this->newMessage = '';
            $this->loadConversations();
            $this->getMessageStatuses();
            
            // 4. Scroll down
            $this->dispatch('scroll-down');
        } catch (\Exception $e) {
            Log::error('sendMessage: Failed to send message', [
                'store_id' => $storeId,
                'customer_phone' => $this->selectedPhone,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function messageStatus(WhatsAppMessage $message): ?array
    {
        $status = $this->messageStatuses[$message->id] ?? null;

        return match ($status) {
            'pending', 'sending' => ['icon' => '⏱️', 'color' => '#6b7280'],
            'unknown'   => ['icon' => '?', 'color' => '#d97706'],
            'sent'      => ['icon' => '✓', 'color' => '#6b7280'],
            'delivered' => ['icon' => '✓✓', 'color' => '#6b7280'],
            'read'      => ['icon' => '✓✓', 'color' => '#2563eb'],
            'failed'    => ['icon' => '✗', 'color' => '#dc2626'],
            default     => null,
        };
    }

    /**
     * Handle bot_active toggle changes.
     *
     * El estado del bot se guarda en la conversación (store + cliente).
     * Activar/desactivar el bot nunca crea ni modifica pedidos (leads).
     */
    public function updatedBotActive(bool $value): void
    {
        $storeId = $this->selectedPhone ? $this->resolveStoreIdForPhone($this->selectedPhone) : null;

        if (!$storeId) {
            Log::warning('updatedBotActive: Missing phone or store_id');
            $this->notifyAmbiguousStore();
            return;
        }

        try {
            
            // IMPORTANT: Cast value to boolean and log exactly what we're saving
            $botActiveValue = (bool) $value;
            
            Log::info('updatedBotActive: Toggle switch changed', [
                'store_id' => $storeId,
                'customer_phone' => $this->selectedPhone,
                'raw_value' => $value,
                'cast_value' => $botActiveValue,
                'value_type' => gettype($value),
            ]);
            
            $conversation = Conversation::setBotActive(ConversationContext::workshop($storeId), (string) $this->selectedPhone, $botActiveValue);
            $this->selectedConversationId = $conversation->id;

            Log::info('Bot Active status toggled (conversation)', [
                'store_id' => $storeId,
                'customer_phone' => $this->selectedPhone,
                'bot_active_saved' => $conversation->bot_active,
            ]);
        } catch (\Exception $e) {
            Log::error('updatedBotActive: Failed to update status', [
                'customer_phone' => $this->selectedPhone,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Handle store filter change for superusers
     * Clears selected phone and reloads conversations with new store filter
     */
    public function updatedFilterStoreId($value): void
    {
        if (!Auth::user()?->is_super_admin) {
            return;
        }

        $this->filterStoreId = (int) $value ?: null;
        $this->selectedPhone = null;
        $this->messages = [];
        $this->loadConversations();
        
        Log::info('Store filter changed by superuser', [
            'user_id' => Auth::id(),
            'filter_store_id' => $this->filterStoreId,
        ]);
    }

    public function sendTemplate(int $templateId, array $customValues = [], ?string $externalPhone = null): void
    {
        $targetPhone = $this->selectedPhone;
        $isExternalSend = false;

        if (!empty($externalPhone)) {
            if (!Phone::isValid($externalPhone)) {
                Log::warning('sendTemplate: invalid external phone format');
                $this->dispatch('template-sent-error');
                return;
            }

            $targetPhone = Phone::normalize($externalPhone);
            $isExternalSend = true;
        }

        $storeId = $targetPhone ? $this->resolveStoreIdForPhone($targetPhone) : null;

        if (!$storeId) {
            Log::warning('sendTemplate: store_id could not be resolved', ['selected_phone' => $this->selectedPhone, 'external_phone' => $externalPhone]);
            $this->notifyAmbiguousStore();
            $this->dispatch('template-sent-error');
            return;
        }

        if (!Store::whereKey($storeId)->exists()) {
            $this->dispatch('template-sent-error');
            return;
        }

        $context = ConversationContext::workshop($storeId);

        // Plantillas de plataforma: solo las aprobadas por Meta se envían.
        $template = WhatsAppTemplate::approved()->findOrFail($templateId);

        // Comunicación comercial: exige autorización comercial vigente del contacto.
        if ($template->isCommercial() && $targetPhone
            && !app(\App\Services\Identity\ConsentService::class)->hasConsent($targetPhone, \App\Models\ContactConsent::PURPOSE_COMMERCIAL)) {
            Log::warning('sendTemplate: plantilla comercial sin autorización comercial del contacto', ['template_id' => $template->id]);
            Notification::make()
                ->title('Sin autorización comercial')
                ->body('Este contacto no ha autorizado comunicaciones comerciales. Las plantillas de marketing no se pueden enviar.')
                ->danger()
                ->send();
            $this->dispatch('template-sent-error');
            return;
        }

        if ($template->requires_phone_input && !$isExternalSend) {
            Log::warning('sendTemplate: template requires external phone but none was provided', ['template_id' => $templateId]);
            $this->dispatch('template-sent-error');
            return;
        }

        $targetPhone = $targetPhone ? (string) $targetPhone : null;
        if (!$targetPhone) {
            Log::warning('sendTemplate: target phone is missing', ['template_id' => $templateId]);
            $this->dispatch('template-sent-error');
            return;
        }

        // Envío proactivo a un número nuevo: se apaga el bot en su
        // conversación (atención humana).
        if ($isExternalSend && !Conversation::where('customer_phone', $targetPhone)->where('context_key', $context->key())->exists()) {
            Conversation::setBotActive($context, $targetPhone, false);
        }

        $parametersMap = $template->parameters_map ?? [];
        // Autorrelleno de variables: solo datos de la conversación. Los
        // demás valores los escribe el operador.
        $contactData = [
            'customer_phone' => $targetPhone,
        ];

        Log::info('sendTemplate: envío manual de plantilla', [
            'store_id'       => $storeId,
            'template_id'    => $template->id,
            'external_send'  => $isExternalSend,
            'variable_count' => count($parametersMap),
        ]);

        $resolvedValues = [];
        foreach ($parametersMap as $position => $fieldKey) {
            $idx = (int) $position - 1;
            $override = $customValues[$idx] ?? null;
            $resolvedValues[$idx] = ($override !== '' && $override !== null)
                ? $override
                : ($contactData[$fieldKey] ?? '');
        }
        ksort($resolvedValues);

        $conversation = Conversation::forContext($context, $targetPhone);

        $this->selectedConversationId = $conversation->id;
        $this->selectedPhone = $targetPhone;

        $chatMessage = WhatsAppMessage::create([
            ...$context->attributes(),
            'customer_phone' => $targetPhone,
            'content'        => $renderedBody = $template->body_preview,
            'role'           => 'assistant',
        ]);

        foreach (array_values($resolvedValues) as $index => $value) {
            $placeholder = '{{'. ($index + 1). '}}';
            $renderedBody = str_replace($placeholder, $value, $renderedBody);
        }

        $chatMessage->update(['content' => $renderedBody]);

        $sent = WhatsAppService::sendTemplateMessage(
            to:           $targetPhone,
            templateName: $template->name,
            languageCode: $template->language,
            variables:    array_values($resolvedValues),
            messageId:    $chatMessage->id,
        );

        if ($sent) {
            Notification::make()
                ->title('Plantilla enviada')
                ->body('El mensaje fue enviado correctamente al cliente.')
                ->success()
                ->send();

            // Re-engagement: reactiva el bot.
            if ($template->is_reengagement) {
                Conversation::setBotActive($context, $targetPhone, true);
            }

            $this->selectConversation($targetPhone);
            $this->getMessageStatuses();
        } else {
            Notification::make()
                ->title('Error al enviar')
                ->body('Meta no pudo entregar la plantilla. Revisa los logs.')
                ->danger()
                ->send();
        }
    }

    /**
     * Taller (contexto workshop) en el que opera el panel para este teléfono.
     *
     * Un mismo teléfono puede conversar con varios talleres (y como
     * propietario o sin registro, contextos sin store), así que el teléfono
     * por sí solo no identifica el taller:
     *  - usuario de taller → siempre su store;
     *  - superadmin con filtro → el store filtrado;
     *  - superadmin sin filtro → solo si el teléfono tiene mensajes en UN
     *    único taller; si hay varios, null (debe elegir el taller en el filtro).
     * El panel no escribe en contextos de propietario ni sin registro.
     */
    protected function resolveStoreIdForPhone(?string $phone): ?int
    {
        if (!Auth::user()?->is_super_admin) {
            return Auth::user()?->store_id;
        }

        if ($this->filterStoreId) {
            return $this->filterStoreId;
        }

        if (!$phone) {
            return null;
        }

        $storeIds = WhatsAppMessage::query()
            ->where('customer_phone', $phone)
            ->whereNotNull('store_id')
            ->distinct()
            ->pluck('store_id');

        return $storeIds->count() === 1 ? (int) $storeIds->first() : null;
    }

    protected function notifyAmbiguousStore(): void
    {
        if (Auth::user()?->is_super_admin && !$this->filterStoreId) {
            Notification::make()
                ->title('Selecciona un taller')
                ->body('Este contacto tiene conversaciones con varios talleres (o ninguno). Filtra por taller para enviar.')
                ->warning()
                ->send();
        }
    }

    // Este método se llamará desde el script del modal tras un envío exitoso
    #[On('template-sent')] 
    public function handleTemplateSent()
    {
        $this->loadConversations();
        $this->dispatch('scroll-down');
        Log::info('Chat refreshed after template send', ['phone' => $this->selectedPhone]);
    }

}