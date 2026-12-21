<?php

namespace Iquesters\Payment\Services;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Carbon;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Payment\Contracts\MoneyHold;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Models\LedgerEntry;

/**
 * When an order's online money can be withdrawn: some days after it was paid
 * (the setting withdrawal_hold_days) and, when another module holds it
 * (MoneyHold), as many days after that ends. Until then refunds come out of it.
 */
class MoneyHolds
{
    use Loggable;

    /** What an order puts in the ledger: held together, so a refund comes out of the money it was. */
    private const TYPES = [LedgerEntry::COLLECTION, LedgerEntry::GATEWAY_FEE, LedgerEntry::PLATFORM_FEE, LedgerEntry::REFUND];

    /** @param  Closure(): iterable<MoneyHold>  $holds */
    public function __construct(private Closure $holds) {}

    /** Null: held, with no end yet. */
    public function availableAt(Order $order, CarbonInterface $paidAt): ?CarbonInterface
    {
        $days = $this->days();
        $at = $paidAt->copy()->addDays($days);
        foreach (($this->holds)() as $rule) {
            $hold = $rule->holdFor($order);
            if ($hold === null) {
                continue;
            }
            if ($hold->until === null) {
                return null;
            }
            $at = $at->max(Carbon::instance($hold->until)->addDays($days));
        }

        return $at;
    }

    /** What holds these orders changed (an event was moved, cancelled): their money follows. */
    public function refresh(iterable $orderIds): void
    {
        $paid = LedgerEntry::query()->with('order')->where('type', LedgerEntry::COLLECTION)->whereIn('order_id', collect($orderIds)->all());
        foreach ($paid->lazyById(100) as $entry) {
            if (! $entry->order) {
                continue;
            }
            $at = $this->availableAt($entry->order, $entry->created_at);
            if ($at?->getTimestamp() === $entry->available_at?->getTimestamp()) {
                continue;
            }
            LedgerEntry::query()->where('order_id', $entry->order_id)->whereIn('type', self::TYPES)->update(['available_at' => $at]);
            static::logInfo('Online money held to another time', ['order' => $entry->order->reference, 'until' => $at?->toIso8601String() ?? 'no end yet']);
        }
    }

    public function days(): int
    {
        return max(0, (int) ConfProvider::from(Module::PAYMENT)->withdrawal_hold_days);
    }
}
