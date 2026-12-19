<?php

namespace Iquesters\Payment\Contracts;

use Iquesters\Commerce\Models\Order;
use Iquesters\Payment\Support\Hold;

/**
 * Why an order's online money can't be withdrawn yet, from the module that
 * sold it (an event: until it is over). Tag the class with TAG in that
 * module's service provider; call MoneyHolds::refresh() when its answer changes.
 */
interface MoneyHold
{
    public const TAG = 'payment.money-holds';

    /** Null when the order isn't this module's, or nothing holds it. */
    public function holdFor(Order $order): ?Hold;
}
