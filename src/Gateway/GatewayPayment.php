<?php

namespace Iquesters\Payment\Gateway;

/** A payment as the gateway describes it (amounts in the smallest unit, e.g. paise). */
final readonly class GatewayPayment
{
    public const CAPTURED = 'captured';

    public const AUTHORISED = 'authorized';

    /** Taken, and all of it given back since. */
    public const REFUNDED = 'refunded';

    public function __construct(
        public string $id,
        public string $orderId,
        public string $status,
        public int $amount,
        public string $currency,
        /** The gateway's fee with tax; null when it doesn't say. */
        public ?int $fee = null,
        /** upi | card | netbanking… */
        public ?string $method = null,
        /** Why it failed. */
        public ?string $error = null,
    ) {}

    public function isCaptured(): bool
    {
        return $this->status === self::CAPTURED;
    }

    /** A payment given back, as it was when it was taken. */
    public function asTaken(): self
    {
        return $this->status === self::REFUNDED
            ? new self($this->id, $this->orderId, self::CAPTURED, $this->amount, $this->currency, $this->fee, $this->method, $this->error)
            : $this;
    }

    public function isAuthorised(): bool
    {
        return $this->status === self::AUTHORISED;
    }
}
