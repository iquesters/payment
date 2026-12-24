<?php

use Illuminate\Support\Facades\Route;
use Iquesters\Foundation\Http\Middleware\EnsureHostAccess;
use Iquesters\Payment\Http\Controllers\CheckoutController;
use Iquesters\Payment\Http\Controllers\DonationController;
use Iquesters\Payment\Http\Controllers\GatewayWebhookController;
use Iquesters\Payment\Http\Controllers\MoneyController;
use Iquesters\Payment\Http\Controllers\MyPaymentsController;
use Iquesters\Payment\Http\Controllers\OnlineSettingsController;
use Iquesters\Payment\Http\Controllers\PayController;
use Iquesters\Payment\Http\Controllers\PaymentAdminController;
use Iquesters\Payment\Http\Controllers\PaymentSettingsController;
use Iquesters\Payment\Http\Controllers\ReceiptController;
use Iquesters\Payment\Http\Controllers\WithdrawalController;
use Iquesters\Foundation\Support\Uid;

$ulid = Uid::PATTERN;

// Razorpay's messages: signed, no session or CSRF (so outside "web").
Route::post('payment/webhooks/razorpay', [GatewayWebhookController::class, 'razorpay'])->name('payment.webhooks.razorpay');

// Paying online and the receipt: attendees come here from the pay page, the public site and the
// apps by a signed link, signed in or not, also when this site is for hosts only.
Route::middleware('web')->withoutMiddleware(EnsureHostAccess::class)->prefix('payment')->name('payment.')->group(function () use ($ulid) {
    Route::get('checkout/{uid}', [CheckoutController::class, 'show'])->where('uid', $ulid)->middleware(['signed:relative', 'throttle:60,1'])->name('checkout');
    Route::post('checkout/{uid}/confirm', [CheckoutController::class, 'confirm'])->where('uid', $ulid)->middleware('throttle:30,1')->name('checkout.confirm');
    // Asked every few seconds by everyone in line, often from one shared address: only reads a file.
    Route::get('checkout-ready', [CheckoutController::class, 'ready'])->name('checkout.ready');
    Route::get('checkout/{uid}/status', [CheckoutController::class, 'status'])->where('uid', $ulid)->middleware('throttle:120,1')->name('checkout.status');
    Route::get('receipts/{uid}', [ReceiptController::class, 'show'])->where('uid', $ulid)->name('receipt');
});

Route::middleware(['web', 'auth'])->group(function () use ($ulid) {
    // Attendee pages: off with the payment setting public_pages (then they go to the public site).
    Route::middleware('public.pages:payment')->group(function () use ($ulid) {
        // The buyer: the pay page of an order (UPI QR) and the proof it posts (form payment-proof).
        Route::get('pay/{uid}', [PayController::class, 'show'])->where('uid', $ulid)->name('payment.pay');
        Route::post('pay/{uid}', [PayController::class, 'store'])->where('uid', $ulid)->name('payment.pay.store');
        Route::post('pay/{uid}/start', [PayController::class, 'start'])->where('uid', $ulid)->name('payment.pay.start');

        // Giving to an organisation (its public page's "Donate"): the form, then an order and the pay page.
        Route::get('donate/{uid}', [DonationController::class, 'show'])->where('uid', $ulid)->name('payment.donate');
        Route::post('donate/{uid}', [DonationController::class, 'store'])->where('uid', $ulid)->name('payment.donate.store');
    });

    // My payments (generic table payment-mine-table): the person's own orders, any organisation.
    // Not behind public_pages: its menu item stays, and the table loads its rows from here.
    Route::get('payment/mine/data', [MyPaymentsController::class, 'data'])->name('payment.mine.data');
    Route::get('payment/mine/data/{uid}', [MyPaymentsController::class, 'record'])->where('uid', $ulid)->name('payment.mine.record');
    Route::get('payment/mine/{uid}/summary', [MyPaymentsController::class, 'summary'])->where('uid', $ulid)->name('payment.mine.summary');

    // The screenshot: the buyer and the admins of the order (checked in the controller).
    Route::get('payment/payments/{uid}/proof', [PaymentAdminController::class, 'proof'])->where('uid', $ulid)->name('payment.payments.proof');

    // Super-admins and org-admins; the controllers limit them to their organisations.
    // "Record a payment" for one order, filled in ({uid} = the order; e.g. from an event registration): for who manages that order.
    Route::get('payment/orders/{uid}/record', [PaymentAdminController::class, 'recordFor'])->where('uid', $ulid)->name('payment.orders.record');
    Route::post('payment/orders/{uid}/record', [PaymentAdminController::class, 'recordPaid'])->where('uid', $ulid)->name('payment.orders.record.store');

    Route::middleware('ensure.payment.manager')->prefix('payment')->name('payment.')->group(function () use ($ulid) {
        // The generic table payment-table: rows, records, the summary section.
        Route::get('payments/data', [PaymentAdminController::class, 'data'])->name('payments.data');
        Route::get('payments/data/{uid}', [PaymentAdminController::class, 'record'])->where('uid', $ulid)->name('payments.record');
        Route::get('payments/{uid}/summary', [PaymentAdminController::class, 'summary'])->where('uid', $ulid)->name('payments.summary');
        Route::post('payments/{uid}/decision', [PaymentAdminController::class, 'decide'])->where('uid', $ulid)->name('payments.decide');
        Route::post('payments/mark-paid', [PaymentAdminController::class, 'markPaid'])->name('payments.mark-paid');

        // How each organisation takes money (form payment-settings).
        Route::get('settings', [PaymentSettingsController::class, 'index'])->name('settings.index');
        Route::get('settings/{uid}', [PaymentSettingsController::class, 'edit'])->where('uid', '[A-Za-z0-9-]+')->name('settings.edit');
        Route::put('settings/{uid}', [PaymentSettingsController::class, 'update'])->where('uid', '[A-Za-z0-9-]+')->name('settings.update');

        // Money: what an organisation collected online, and its withdrawals.
        Route::get('money', [MoneyController::class, 'index'])->name('money.index');
        Route::get('money/{uid}', [MoneyController::class, 'show'])->where('uid', $ulid)->name('money.show');
        Route::get('money/{uid}/data', [MoneyController::class, 'data'])->where('uid', $ulid)->name('money.data');
        Route::put('money/{uid}/payout', [MoneyController::class, 'payout'])->where('uid', $ulid)->name('money.payout');
        Route::post('money/{uid}/withdraw', [MoneyController::class, 'withdraw'])->where('uid', $ulid)->middleware('throttle:10,1')->name('money.withdraw');
        Route::get('withdrawals/data', [WithdrawalController::class, 'data'])->name('withdrawals.data');
        Route::get('withdrawals/data/{uid}', [WithdrawalController::class, 'record'])->where('uid', $ulid)->name('withdrawals.record');
        Route::get('withdrawals/{uid}/summary', [WithdrawalController::class, 'summary'])->where('uid', $ulid)->name('withdrawals.summary');
        Route::post('withdrawals/{uid}/cancel', [WithdrawalController::class, 'cancel'])->where('uid', $ulid)->name('withdrawals.cancel');
        Route::post('withdrawals/{uid}/decision', [WithdrawalController::class, 'decide'])->where('uid', $ulid)->name('withdrawals.decide');

        // Super-admins (checked in the controller): Razorpay on or off, its keys and the fees (form payment-online).
        Route::get('online', [OnlineSettingsController::class, 'edit'])->name('online.edit');
        Route::put('online', [OnlineSettingsController::class, 'update'])->name('online.update');
    });
});
