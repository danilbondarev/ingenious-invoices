<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Invoices\Presentation\Http\InvoiceController;

// {id} must be a UUID: anything else does not match a route and is a 404 (DESIGN.md §6).
Route::prefix('invoices')
    ->name('invoices.')
    ->controller(InvoiceController::class)
    ->group(static function (): void {
        Route::post('/', 'store')->name('store');
        Route::get('/{id}', 'show')->whereUuid('id')->name('show');
        Route::post('/{id}/send', 'send')->whereUuid('id')->name('send');
    });
