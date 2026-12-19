<?php

namespace Iquesters\Payment\Gateway;

/**
 * A service that takes money online (Razorpay today). The rest of the module
 * only knows this, so another gateway is one more class and one binding in the
 * service provider. Amounts are in the smallest unit (paise).
 */
interface OnlineGateway
{
    /** Its short name, as stored: "razorpay". */
    public function name(): string;

    /** Turned on for the site and set up. */
    public function ready(): bool;

    /** No real money moves (the gateway's test keys). */
    public function isTest(): bool;

    /** The public id of the account used (a payment made in another account can't be finished in this one). */
    public function account(): string;

    /** The page that shows the gateway's payment window. */
    public function checkoutView(): string;

    /**
     * Start a payment; answers the gateway's order id.
     *
     * @throws GatewayException
     */
    public function createOrder(int $amount, string $currency, string $reference, array $notes = []): string;

    /** @throws GatewayException */
    public function payment(string $paymentId): GatewayPayment;

    /**
     * @return array<int, GatewayPayment> the payments tried for one of the gateway's orders
     *
     * @throws GatewayException
     */
    public function paymentsOf(string $orderId): array;

    /**
     * Take a payment that is only authorised.
     *
     * @throws GatewayException
     */
    public function capture(string $paymentId, int $amount, string $currency): GatewayPayment;

    /** The payment window's answer really came from the gateway. */
    public function checkoutSignatureOk(string $orderId, string $paymentId, string $signature): bool;

    /** A message really came from the gateway (the signature of its raw body). */
    public function webhookSignatureOk(string $body, string $signature): bool;

    /** The message, read. $id: the gateway's id of the message (its header), if it sends one. */
    public function webhookEvent(string $body, string $id): GatewayEvent;
}
