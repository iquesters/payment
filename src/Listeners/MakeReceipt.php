<?php

namespace Iquesters\Payment\Listeners;

use Iquesters\Commerce\Events\OrderPaid;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Payment\Services\Receipts;

/** An order became paid: its receipt is numbered. A problem here never stops the payment (the receipt is made when it is opened). */
class MakeReceipt
{
    use Loggable;

    public function __construct(private Receipts $receipts) {}

    public function handle(OrderPaid $event): void
    {
        try {
            $this->receipts->for($event->order);
        } catch (\Throwable $e) {
            static::logError('The receipt could not be made', ['order' => $event->order->reference, 'reason' => $e->getMessage()]);
        }
    }
}
