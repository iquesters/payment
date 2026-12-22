<?php

namespace Iquesters\Payment\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Payment\Gateway\GatewayException;
use Iquesters\Payment\Gateway\OnlineGateway;
use Iquesters\Payment\Models\GatewayOrder;
use Iquesters\Payment\Services\OnlinePayments;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Support\CheckoutLinks;

/**
 * The page an order is paid online on (/payment/checkout/{order uid}, a signed
 * link from Support\CheckoutLinks, so no sign-in here): the amount and the
 * gateway's payment window. The payer comes from the pay page, the public
 * site or an app, and goes back there (?return).
 */
class CheckoutController extends Controller
{
    use Loggable;

    public function __construct(private OnlinePayments $payments, private OnlineGateway $gateway) {}

    public function show(Request $request, string $uid): View
    {
        // The database is changing for a new version: nothing is read from it, they wait in line.
        if (Deploying::on()) {
            return view('payment::checkout.wait', [
                'return' => CheckoutLinks::safeReturn($request->query('return')),
                'link' => $request->getRequestUri(),
                'message' => (string) rescue(fn () => ConfProvider::from(Module::PAYMENT)->payment_wait_message, 'We are updating Payments for a moment.', false),
            ]);
        }
        $order = Order::query()->with(['organisation', 'lines'])->where('uid', $uid)->firstOrFail();
        $page = [
            'order' => $order,
            'return' => CheckoutLinks::safeReturn($request->query('return')),
            'gatewayOrder' => null,
            'problem' => null,
            'test' => $this->gateway->isTest(),
        ];
        if ($order->isPaid()) {
            return view($this->gateway->checkoutView(), $page);
        }
        try {
            $page['gatewayOrder'] = $this->payments->start($order, $order->user_id ? (int) $order->user_id : null);
        } catch (\DomainException|GatewayException $e) {
            static::logWarning('Online payment could not start', ['order' => $order->reference, 'reason' => $e->getMessage()]);
            $page['problem'] = $e->getMessage();
        }

        return view($this->gateway->checkoutView(), $page + [
            'account' => $this->gateway->account(),
            'amount' => $page['gatewayOrder'] ? OnlinePayments::minor($page['gatewayOrder']->amount) : 0,
        ]);
    }

    /** The payment window's answer ({uid} = our gateway order). Trusted only through the gateway's signature. */
    public function confirm(Request $request, string $uid): JsonResponse
    {
        abort_if(Deploying::on(), 503); // The page asks again in a moment.
        $gatewayOrder = GatewayOrder::query()->where('uid', $uid)->firstOrFail();
        $data = $request->validate([
            'payment_id' => ['required', 'string', 'max:64'],
            'signature' => ['required', 'string', 'max:200'],
        ]);
        try {
            $gatewayOrder = $this->payments->confirm($gatewayOrder, $data['payment_id'], $data['signature']);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return $this->answer($gatewayOrder);
    }

    /** Whether it is paid yet (the page asks while a payment is being confirmed). */
    public function status(string $uid): JsonResponse
    {
        abort_if(Deploying::on(), 503);
        return $this->answer(GatewayOrder::query()->where('uid', $uid)->firstOrFail());
    }

    /** May those waiting in line go on? */
    public function ready(): JsonResponse
    {
        return response()->json(['ready' => ! Deploying::on()]);
    }

    private function answer(GatewayOrder $gatewayOrder): JsonResponse
    {
        return response()->json(['success' => true, 'status' => $gatewayOrder->status]);
    }
}
