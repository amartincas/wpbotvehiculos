<?php

use App\Http\Controllers\WhatsAppController;
use App\Http\Middleware\VerifyMetaSignature;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

// ── Public webhook routes (no auth — Meta calls these directly) ─────────────
// Un único webhook para todos los restaurantes: el store se resuelve por
// value.metadata.phone_number_id dentro del controlador.
Route::prefix('whatsapp')->group(function () {
    Route::get('/webhook',  [WhatsAppController::class, 'verify']);
    Route::post('/webhook', [WhatsAppController::class, 'handle'])
        ->middleware(VerifyMetaSignature::class);
});
