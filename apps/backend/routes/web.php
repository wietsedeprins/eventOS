<?php

use EventOS\Modules\Payments\Http\Controllers\SandboxCheckoutController;
use Illuminate\Support\Facades\Route;

// EventOS backend is API-only. The SPA frontends are served separately (see docs/DEPLOYMENT.md).

// Hosted payment page of the sandbox payment provider (development/test only; no card data).
if (config('eventos.payments.providers.sandbox.enabled')) {
    Route::get('sandbox/checkout/{reference}', [SandboxCheckoutController::class, 'show'])
        ->where('reference', 'sbx_pay_[a-z0-9]{20}')->name('sandbox.checkout.show');
    Route::post('sandbox/checkout/{reference}', [SandboxCheckoutController::class, 'complete'])
        ->where('reference', 'sbx_pay_[a-z0-9]{20}')->middleware('throttle:30,1')->name('sandbox.checkout.complete');
}
