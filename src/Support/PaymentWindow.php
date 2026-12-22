<?php

namespace Iquesters\Payment\Support;

use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Models\GatewayOrder;

/**
 * Who has the gateway's payment window open right now. It is over when they paid, closed it,
 * their time to pay ran out, or the window closed itself (setting payment_window_minutes: a phone
 * that was switched off can't say so). A new version goes live only when none is open
 * (foundation Deploying); who starts to pay meanwhile waits in line on the payment page.
 */
final class PaymentWindow
{
    public static function opened(GatewayOrder $row): void
    {
        $row->forceFill(['window_opened_at' => now(), 'window_closed_at' => null])->save();
    }

    public static function closed(GatewayOrder $row): void
    {
        $row->forceFill(['window_closed_at' => now()])->save();
    }

    public static function isOpen(?GatewayOrder $row): bool
    {
        return $row !== null && self::open()->whereKey($row->id)->exists();
    }

    /** Must this payer wait in line? Not one whose window is open already. */
    public static function mustWait(?GatewayOrder $row): bool
    {
        return Deploying::on() && ! self::isOpen($row);
    }

    public static function count(): int
    {
        return self::open()->count();
    }

    /** Seconds the gateway's window stays open. */
    public static function seconds(): int
    {
        return max(1, (int) ConfProvider::from(Module::PAYMENT)->payment_window_minutes) * 60;
    }

    private static function open(): \Illuminate\Database\Eloquent\Builder
    {
        return GatewayOrder::query()
            ->where('status', GatewayOrder::STATUS_CREATED)
            ->where('window_opened_at', '>', now()->subSeconds(self::seconds()))
            ->whereNull('window_closed_at')
            ->whereHas('order', fn ($order) => $order->whereIn('status', [\Iquesters\Commerce\Models\Order::STATUS_AWAITING_PAYMENT, \Iquesters\Commerce\Models\Order::STATUS_REJECTED, \Iquesters\Commerce\Models\Order::STATUS_UNDER_REVIEW]));
    }
}
