<?php

namespace Iquesters\Payment\Gateway;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Payment\Config\PaymentConf;
use Iquesters\Payment\Enums\Module;

/**
 * Razorpay (the few API calls needed, no SDK). On or off and its keys are the
 * payment settings razorpay_* (PaymentConf).
 */
class RazorpayGateway implements OnlineGateway
{
    use Loggable;

    public const NAME = 'razorpay';

    public const API = 'https://api.razorpay.com/v1';

    /** How the public id of its test keys starts. */
    public const TEST_KEY = 'rzp_test_';

    private const KINDS = [
        'payment.captured' => GatewayEvent::PAID,
        'order.paid' => GatewayEvent::PAID,
        'payment.failed' => GatewayEvent::FAILED,
        'refund.processed' => GatewayEvent::REFUNDED,
    ];

    public function name(): string
    {
        return self::NAME;
    }

    public function ready(): bool
    {
        $conf = $this->conf();

        return $conf->razorpay_enabled && $this->account() !== '' && (string) $conf->razorpay_key_secret !== '';
    }

    public function isTest(): bool
    {
        return str_starts_with($this->account(), self::TEST_KEY);
    }

    public function account(): string
    {
        return (string) $this->conf()->razorpay_key_id;
    }

    public function checkoutView(): string
    {
        return 'payment::checkout.razorpay';
    }

    public function createOrder(int $amount, string $currency, string $reference, array $notes = []): string
    {
        $order = $this->call('create order', fn (PendingRequest $http) => $http->post('/orders', [
            'amount' => $amount,
            'currency' => $currency,
            // Razorpay takes at most 40 characters.
            'receipt' => mb_substr($reference, 0, 40),
            'notes' => (object) $notes,
        ]));
        if (empty($order['id'])) {
            throw new GatewayException('The payment service could not start this payment. Please try again in a minute.');
        }

        return (string) $order['id'];
    }

    public function payment(string $paymentId): GatewayPayment
    {
        return $this->toPayment($this->call('read payment', fn (PendingRequest $http) => $http->get('/payments/'.rawurlencode($paymentId))));
    }

    public function paymentsOf(string $orderId): array
    {
        $list = $this->call('read order payments', fn (PendingRequest $http) => $http->get('/orders/'.rawurlencode($orderId).'/payments'));

        return array_map(fn ($payment) => $this->toPayment((array) $payment), array_values((array) ($list['items'] ?? [])));
    }

    public function capture(string $paymentId, int $amount, string $currency): GatewayPayment
    {
        return $this->toPayment($this->call('capture payment', fn (PendingRequest $http) => $http->post('/payments/'.rawurlencode($paymentId).'/capture', [
            'amount' => $amount,
            'currency' => $currency,
        ])));
    }

    public function checkoutSignatureOk(string $orderId, string $paymentId, string $signature): bool
    {
        return $this->signed($orderId.'|'.$paymentId, $signature, (string) $this->conf()->razorpay_key_secret);
    }

    public function webhookSignatureOk(string $body, string $signature): bool
    {
        return $this->signed($body, $signature, (string) $this->conf()->razorpay_webhook_secret);
    }

    public function webhookEvent(string $body, string $id): GatewayEvent
    {
        $data = (array) json_decode($body, true);
        $type = (string) ($data['event'] ?? '');
        $payment = $data['payload']['payment']['entity'] ?? null;
        $refund = $data['payload']['refund']['entity'] ?? null;

        return new GatewayEvent(
            // Without Razorpay's own id: the message's fingerprint.
            $id !== '' ? $id : hash('sha256', $body),
            $type,
            self::KINDS[$type] ?? GatewayEvent::OTHER,
            is_array($payment) ? $this->toPayment($payment) : null,
            is_array($refund) ? new GatewayRefund((string) ($refund['id'] ?? ''), (string) ($refund['payment_id'] ?? ''), (int) ($refund['amount'] ?? 0)) : null,
        );
    }

    private function toPayment(array $entity): GatewayPayment
    {
        return new GatewayPayment(
            (string) ($entity['id'] ?? ''),
            (string) ($entity['order_id'] ?? ''),
            (string) ($entity['status'] ?? ''),
            (int) ($entity['amount'] ?? 0),
            (string) ($entity['currency'] ?? 'INR'),
            isset($entity['fee']) ? (int) $entity['fee'] : null,
            isset($entity['method']) ? mb_substr((string) $entity['method'], 0, 32) : null,
            isset($entity['error_description']) ? (string) $entity['error_description'] : null,
        );
    }

    private function signed(string $text, string $signature, string $secret): bool
    {
        return $secret !== '' && $signature !== '' && hash_equals(hash_hmac('sha256', $text, $secret), $signature);
    }

    /** @param callable(PendingRequest): Response $request */
    private function call(string $what, callable $request): array
    {
        if (! $this->ready()) {
            throw new GatewayException('Online payments are turned off.');
        }
        $conf = $this->conf();
        try {
            $response = $request(Http::baseUrl(self::API)->withBasicAuth($conf->razorpay_key_id, $conf->razorpay_key_secret)
                ->acceptJson()->asJson()->connectTimeout(10)->timeout(20));
        } catch (ConnectionException) {
            static::logError("Razorpay could not be reached: {$what}");
            throw new GatewayException('The payment service could not be reached. Please try again in a minute.');
        }
        if ($response->failed()) {
            // Never the keys: only the status and Razorpay's own words.
            static::logError("Razorpay refused: {$what}", ['status' => $response->status(), 'error' => (string) $response->json('error.description')]);
            throw new GatewayException($response->status() === 401
                ? 'The payment service is not set up correctly. Please contact the organisers.'
                : 'The payment service could not start this payment. Please try again in a minute.');
        }

        return (array) $response->json();
    }

    /** @return PaymentConf */
    private function conf()
    {
        return ConfProvider::from(Module::PAYMENT);
    }
}
