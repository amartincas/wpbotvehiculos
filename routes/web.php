<?php

use Illuminate\Support\Facades\Route;

// Filament handles the root path, authentication, and dashboard
// No need to define routes here - Filament will intercept and handle them

// Archivo de un comprobante de pago (solo superadmin; lo verifica el controlador).
Route::get('payment-receipts/{receipt}/file', \App\Http\Controllers\PaymentReceiptFileController::class)
    ->name('payment-receipts.file');

require __DIR__.'/settings.php';