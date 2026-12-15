<?php

namespace Iquesters\Payment\Tests\Concerns;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Models\GatewayOrder;
use Iquesters\Payment\Models\PaymentMethod;
use Iquesters\Payment\Services\OnlinePayments;

/** A pretend Razorpay: its orders and payments live here, nothing leaves the machine. */
trait UsesRazorpay
{
    protected string $keySecret = 'test-key-secret';

    protected string $hookSecret = 'test-hook-secret';

    /** @var array<string, array> its payments, by id */
    protected array $razorpayPayments = [];

    protected int $razorpayOrders = 0;

    protected bool $razorpayDown = false;

    /** Payments Razorpay refuses to capture (e.g. expired). */
    protected array $razorpayRefusesCapture = [];

    protected function razorpayOn(array $conf = []): void
    {
        $this->paymentConf($conf + [
            'razorpay_enabled' => true,
            'razorpay_key_id' => 'rzp_test_ABC123',
            'razorpay_key_secret' => $this->keySecret,
            'razorpay_webhook_secret' => $this->hookSecret,
        ]);
        Http::fake(['api.razorpay.com/*' => fn (Request $request) => $this->razorpayAnswers($request)]);
    }

    protected function paymentConf(array $values): void
    {
        ConfProvider::from(Module::PAYMENT)->update($values);
    }

    /** The organisation takes payments online. */
    protected function takesOnline(Organisation $organisation, string $feeBearer = ''): PaymentMethod
    {
        return PaymentMethod::create([
            'organisation_id' => $organisation->id,
            'kind' => PaymentMethod::KIND_RAZORPAY,
            'label' => 'Online',
            'is_active' => true,
            'settings' => ['fee_bearer' => $feeBearer],
        ]);
    }

    /** Someone pays the order in Razorpay's window: the payment Razorpay now knows about. */
    protected function payAtRazorpay(GatewayOrder $row, array $about = []): array
    {
        $id = $about['id'] ?? 'pay_'.str_pad((string) (count($this->razorpayPayments) + 1), 14, 'X', STR_PAD_LEFT);

        return $this->razorpayPayments[$id] = $about + [
            'id' => $id,
            'order_id' => $row->gateway_order_id,
            'status' => 'captured',
            'amount' => (int) round((float) $row->amount * 100),
            'currency' => 'INR',
            'method' => 'upi',
            'fee' => null,
        ];
    }

    /** An order paid online, the whole way. */
    protected function paidOnline(Order $order, array $about = []): GatewayOrder
    {
        $online = app(OnlinePayments::class);
        $row = $online->start($order, $order->user_id);
        $payment = $this->payAtRazorpay($row, $about);

        return $online->confirm($row, $payment['id'], $this->windowSignature($row, $payment['id']));
    }

    protected function windowSignature(GatewayOrder $row, string $paymentId): string
    {
        return hash_hmac('sha256', $row->gateway_order_id.'|'.$paymentId, $this->keySecret);
    }

    /** Razorpay's message to us. */
    protected function webhook(string $event, array $payload, ?string $id = null, ?string $signature = null)
    {
        $body = json_encode(['entity' => 'event', 'event' => $event, 'payload' => array_map(fn ($entity) => ['entity' => $entity], $payload)]);

        return $this->call('POST', '/payment/webhooks/razorpay', [], [], [], array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $signature ?? hash_hmac('sha256', $body, $this->hookSecret),
            'HTTP_X_RAZORPAY_EVENT_ID' => $id,
        ]), $body);
    }

    private function razorpayAnswers(Request $request)
    {
        if ($this->razorpayDown) {
            throw new ConnectionException('No route to host');
        }
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if ($request->method() === 'POST' && $path === '/v1/orders') {
            $this->razorpayOrders++;

            return Http::response(['id' => 'order_'.str_pad((string) $this->razorpayOrders, 14, '0', STR_PAD_LEFT)] + $request->data());
        }
        if (preg_match('#^/v1/orders/([^/]+)/payments$#', $path, $m)) {
            return Http::response(['items' => array_values(array_filter($this->razorpayPayments, fn ($p) => $p['order_id'] === $m[1]))]);
        }
        if (preg_match('#^/v1/payments/([^/]+)/capture$#', $path, $m) && in_array($m[1], $this->razorpayRefusesCapture, true)) {
            return Http::response(['error' => ['description' => 'This payment has expired and cannot be captured']], 400);
        }
        if (preg_match('#^/v1/payments/([^/]+)/capture$#', $path, $m) && isset($this->razorpayPayments[$m[1]])) {
            $this->razorpayPayments[$m[1]]['status'] = 'captured';

            return Http::response($this->razorpayPayments[$m[1]]);
        }
        if (preg_match('#^/v1/payments/([^/]+)$#', $path, $m) && isset($this->razorpayPayments[$m[1]])) {
            return Http::response($this->razorpayPayments[$m[1]]);
        }

        return Http::response(['error' => ['description' => 'The id provided does not exist']], 400);
    }
}
