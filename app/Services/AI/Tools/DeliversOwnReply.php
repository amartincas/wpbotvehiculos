<?php

namespace App\Services\AI\Tools;

/**
 * Tools que, en algunos turnos, entregan ellas mismas la respuesta al
 * usuario (p. ej. una vista previa con botones). Si la entregaron, el texto
 * de la IA no se envía: sería un segundo mensaje redundante.
 */
interface DeliversOwnReply
{
    /** true si en ESTA respuesta la tool ya entregó el mensaje al usuario (se consulta después de finish()). */
    public function deliveredOwnReply(): bool;
}
