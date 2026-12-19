<?php

namespace Iquesters\Payment\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Commerce\Models\Order;
use Iquesters\Payment\Services\Receipts;
use Iquesters\Payment\Support\PaymentAccess;

/**
 * The receipt of a paid order, to print or save as PDF (/payment/receipts/{order uid}):
 * the payer and the organisation's admins signed in here, or anyone with its signed link
 * (the apps and the public site give one to the payer).
 */
class ReceiptController extends Controller
{
    public function show(Request $request, Receipts $receipts, string $uid): View
    {
        $order = Order::query()->with(['organisation', 'lines'])->where('uid', $uid)->firstOrFail();
        abort_unless($request->hasValidSignature(false) || PaymentAccess::canPay($request->user(), $order), 404);
        $receipt = $receipts->for($order);
        abort_unless($receipt, 404, 'This order has no receipt.');

        return view('payment::receipt', ['order' => $order, 'receipt' => $receipt, 'data' => (array) $receipt->data]);
    }
}
