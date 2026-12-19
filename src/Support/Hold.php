<?php

namespace Iquesters\Payment\Support;

use DateTimeInterface;

/** How long an order's money is held: until a time, or with no end yet (e.g. a cancelled event, until people are refunded). */
final readonly class Hold
{
    private function __construct(public ?DateTimeInterface $until) {}

    public static function until(DateTimeInterface $until): self
    {
        return new self($until);
    }

    public static function withNoEnd(): self
    {
        return new self(null);
    }
}
