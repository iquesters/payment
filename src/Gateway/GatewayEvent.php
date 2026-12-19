<?php

namespace Iquesters\Payment\Gateway;

/** A message from the gateway: a payment went through or failed, or money was given back. */
final readonly class GatewayEvent
{
    public const PAID = 'paid';

    public const FAILED = 'failed';

    public const REFUNDED = 'refunded';

    public const OTHER = 'other';

    public function __construct(
        /** The gateway's id of the message: the same one is handled once. */
        public string $id,
        /** The gateway's own name for it, e.g. "payment.captured". */
        public string $type,
        public string $kind,
        public ?GatewayPayment $payment = null,
        public ?GatewayRefund $refund = null,
    ) {}
}
