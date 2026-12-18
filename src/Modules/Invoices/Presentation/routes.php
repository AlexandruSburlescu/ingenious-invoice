<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Invoices\Presentation\Http\Controllers\InvoiceController;

// Any UUID except the nil UUID, which can never be an invoice id: those are plain 404s.
$invoiceId = '(?!00000000-0000-0000-0000-000000000000)[\da-fA-F]{8}-[\da-fA-F]{4}-[\da-fA-F]{4}-[\da-fA-F]{4}-[\da-fA-F]{12}';

Route::prefix('invoices')
    ->name('invoices.')
    ->controller(InvoiceController::class)
    ->group(static function () use ($invoiceId): void {
        Route::post('/', 'store')->middleware('idempotent')->name('store');
        Route::get('/{invoice}', 'show')->where('invoice', $invoiceId)->name('show');
        Route::post('/{invoice}/send', 'send')->where('invoice', $invoiceId)->middleware('idempotent')->name('send');
    });
