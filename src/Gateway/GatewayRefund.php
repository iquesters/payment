<?php

namespace Iquesters\Payment\Gateway;

/** Money the gateway gave back for a payment (in the smallest unit, e.g. paise). */
final readonly class GatewayRefund
{
    public function __construct(
        public string $id,
        public string $paymentId,
        public int $amount,
    ) {}
}
