<?php

namespace App\Http\Controllers;

use App\Models\PaymentReceipt;
use App\Services\Billing\PaymentReceiptService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Archivo de un comprobante de pago (disco privado `local`, sin URL pública).
 *
 * - Autorización en CADA descarga: solo superadmin (los únicos usuarios del
 *   panel; ven todos los talleres). Ocultar el enlace no basta.
 * - Solo rutas que el backend genera (payment_receipts/{id}.{ext}) con un
 *   tipo permitido: nunca una ruta arbitraria.
 * - Imágenes en línea; PDF como descarga, para no interpretarlos en el
 *   origen del panel. Sin caché y sin que el navegador adivine el tipo.
 */
class PaymentReceiptFileController extends Controller
{
    public function __invoke(PaymentReceipt $receipt): Response
    {
        abort_unless(Auth::user()?->is_super_admin, 403);

        $mime = $receipt->mime_type;
        $disk = Storage::disk('local');

        if (! preg_match(PaymentReceiptService::PATH_PATTERN, $receipt->path)
            || ! isset(PaymentReceiptService::ALLOWED_MIME[$mime])
            || ! $disk->exists($receipt->path)) {
            Log::warning('PAYMENT_RECEIPT_FILE_UNAVAILABLE', ['receipt_id' => $receipt->id]);
            abort(404);
        }

        $name = "comprobante-{$receipt->id}." . PaymentReceiptService::EXTENSIONS[$mime];
        $disposition = PaymentReceiptService::ALLOWED_MIME[$mime] === 'image' ? 'inline' : 'attachment';

        return $disk->response($receipt->path, $name, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'",
        ], $disposition);
    }
}
