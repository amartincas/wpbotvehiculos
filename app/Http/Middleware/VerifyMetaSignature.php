<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Valida que el POST del webhook venga realmente de Meta.
 *
 * Meta firma el cuerpo crudo con HMAC-SHA256 usando el app_secret de la App
 * y lo envía en `X-Hub-Signature-256: sha256=<hex>`. Sin esta validación
 * cualquiera podría inyectar mensajes o cambios de estado en nombre de
 * cualquier restaurante.
 *
 * Falla cerrado: si app_secret no está configurado se rechaza todo.
 */
class VerifyMetaSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $appSecret = config('services.whatsapp.app_secret');

        if (empty($appSecret)) {
            Log::error('WhatsApp webhook rechazado: META_APP_SECRET no configurado');
            return response('Forbidden', 403);
        }

        $header = (string) $request->header('X-Hub-Signature-256', '');

        if (!str_starts_with($header, 'sha256=')) {
            Log::warning('WhatsApp webhook rechazado: firma ausente o con formato inválido');
            return response('Forbidden', 403);
        }

        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $appSecret);

        if (!hash_equals($expected, $header)) {
            Log::warning('WhatsApp webhook rechazado: firma inválida');
            return response('Forbidden', 403);
        }

        return $next($request);
    }
}
