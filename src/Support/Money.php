<?php

namespace Iquesters\Payment\Support;

/** Amounts in words people read. */
final class Money
{
    /** "₹1,900", "₹585.84", "-₹14.16". */
    public static function format(string|float|null $amount, ?string $currency = 'INR'): string
    {
        $amount = round((float) $amount, 2);
        $sign = $amount < 0 ? '-' : '';
        $amount = abs($amount);

        return $sign.($currency === 'INR' || ! $currency ? '₹' : $currency.' ').number_format($amount, floor($amount) == $amount ? 0 : 2);
    }
}
