<?php

namespace App\Services\Conversations;

use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Log;

/**
 * Menú interactivo para elegir contexto. Los ids "ctx:<clave>" vuelven en la
 * respuesta y ContextResolver los valida en backend; el menú no concede
 * ningún permiso.
 */
class ContextMenu
{
    public const ID_PREFIX = 'ctx:';

    /** Límites de la Cloud API. */
    public const MAX_BUTTONS = 3;
    public const MAX_BUTTON_TITLE = 20;
    public const MAX_LIST_ROWS = 10;

    /** @param  list<ConversationContext>  $options */
    public static function send(string $phone, array $options, bool $invalid = false): bool
    {
        $body = ($invalid ? "Esa opción no está disponible para tu número.\n\n" : '')
            . 'Tu número tiene varios perfiles. ¿Con cuál quieres continuar? '
            . 'Puedes escribir ' . ContextResolver::SWITCH_COMMAND . ' en cualquier momento para cambiar.';

        $choices = [];
        foreach ($options as $context) {
            $choices[self::ID_PREFIX . $context->key()] = $context->label();
        }

        $fitsButtons = count($choices) <= self::MAX_BUTTONS
            && collect($choices)->every(fn (string $label) => mb_strlen($label) <= self::MAX_BUTTON_TITLE);

        if ($fitsButtons) {
            return WhatsAppService::sendButtons($phone, $body, $choices);
        }

        if (count($choices) > self::MAX_LIST_ROWS) {
            // Limitación conocida: la lista admite 10 filas.
            Log::warning('CONTEXT_MENU_TRUNCATED', ['options' => count($choices)]);
            $choices = array_slice($choices, 0, self::MAX_LIST_ROWS, true);
        }

        return WhatsAppService::sendList($phone, $body, 'Elegir perfil', $choices);
    }
}
