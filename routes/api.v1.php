<?php

/*
|--------------------------------------------------------------------------
| Payment API v1  →  /api/payment/v1/...
|--------------------------------------------------------------------------
| Loaded by foundation's ModuleApi (declared in composer.json extra.platform.api),
| which adds the /api/payment/v1 prefix, the api middleware, the rate limit and the
| "api.payment.v1." name prefix.
|
| My payments for the apps (Http\Controllers\Api\MyPaymentsApiController): the signed-in
| person's own orders, and paying one by UPI. Apps send a Bearer token (Sanctum).
*/

use Illuminate\Support\Facades\Route;
use Iquesters\Payment\Http\Controllers\Api\DonateApiController;
use Iquesters\Payment\Http\Controllers\Api\MyPaymentsApiController;
use Iquesters\Foundation\Support\Uid;

$ulid = Uid::PATTERN;

Route::middleware('auth:sanctum')->prefix('me')->name('me.')->group(function () use ($ulid) {
    Route::get('payments', [MyPaymentsApiController::class, 'index'])->name('payments.index');
    Route::get('payments/{uid}', [MyPaymentsApiController::class, 'show'])->where('uid', $ulid)->name('payments.show');
    Route::post('payments/{uid}/start', [MyPaymentsApiController::class, 'start'])->where('uid', $ulid)->middleware('throttle:20,1')->name('payments.start');
    Route::post('payments/{uid}/checkout', [MyPaymentsApiController::class, 'checkout'])->where('uid', $ulid)->middleware('throttle:20,1')->name('payments.checkout');
    Route::post('payments/{uid}/proof', [MyPaymentsApiController::class, 'proof'])->where('uid', $ulid)->middleware('throttle:10,1')->name('payments.proof');

    // Giving to an organisation (its public page's Donate): the form, then the order to pay.
    Route::get('donate/{uid}', [DonateApiController::class, 'form'])->where('uid', $ulid)->name('donate.form');
    Route::post('donate/{uid}', [DonateApiController::class, 'give'])->where('uid', $ulid)->middleware('throttle:10,1')->name('donate');
});
