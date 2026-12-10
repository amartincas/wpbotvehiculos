<?php

namespace App\Support;

use Throwable;

/**
 * Contexto de log sin datos personales.
 *
 * Los mensajes de WhatsApp traen teléfonos, placas, costos y texto libre del
 * cliente; nada de eso debe llegar a los logs. Este helper deja solo
 * metadatos operativos para diagnosticar.
 */
final class LogContext
{
    /**
     * Clase y ubicación de la excepción, sin su mensaje: el mensaje puede
     * contener datos del cliente (p. ej. una QueryException incluye los
     * valores que se intentaron guardar; un error de proveedor puede repetir
     * parte de la petición).
     *
     * @return array{exception: class-string, location: string}
     */
    public static function exception(Throwable $e): array
    {
        return [
            'exception' => $e::class,
            'location' => basename($e->getFile()) . ':' . $e->getLine(),
        ];
    }

    /**
     * Errores de entrega que reporta Meta, reducidos a código y título (el
     * detalle puede nombrar al destinatario).
     *
     * @param  array<int, array<string, mixed>>  $errors
     * @return list<array{code: mixed, title: mixed}>
     */
    public static function metaErrors(array $errors): array
    {
        return array_values(array_map(fn ($error) => [
            'code' => is_array($error) ? ($error['code'] ?? null) : null,
            'title' => is_array($error) ? ($error['title'] ?? null) : null,
        ], $errors));
    }

    /**
     * Error de la Graph API reducido a sus campos técnicos: el cuerpo
     * completo puede repetir datos del envío.
     *
     * @return array{code: mixed, type: mixed, subcode: mixed}|null
     */
    public static function metaApiError(mixed $body): ?array
    {
        if (!is_array($body) || !isset($body['error']) || !is_array($body['error'])) {
            return null;
        }

        return [
            'code' => $body['error']['code'] ?? null,
            'type' => $body['error']['type'] ?? null,
            'subcode' => $body['error']['error_subcode'] ?? null,
        ];
    }
}
