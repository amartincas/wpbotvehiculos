<?php

namespace App\Services\AI\Tools;

/**
 * Conjunto de tools para un contexto ya autorizado. La identidad (taller,
 * personal, propietario) la fija el sistema en el constructor; las tools
 * nunca reciben store_id, teléfono del remitente ni permisos desde la IA.
 */
interface AgentTools
{
    /** Definiciones en formato OpenAI (function calling). */
    public function definitions(): array;

    /** @return array{ok: bool, data?: mixed, error?: array{code: string, message: string, details?: array}} */
    public function execute(string $name, string $argumentsJson): array;

    /** Instrucciones para el prompt de sistema. */
    public function instructions(): string;

    /**
     * Se llama al terminar la respuesta del agente (también si falla).
     * Puede devolver un aviso del sistema que se agrega a la respuesta.
     */
    public function finish(): ?string;
}
