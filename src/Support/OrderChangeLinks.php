<?php

namespace Iquesters\Payment\Support;

use Iquesters\Commerce\Models\Order;

/**
 * Where an order can be changed before paying, for the pay page's "Change"
 * button. The module that made the order says so (by the order's ref_type),
 * e.g. the event module: its registration form.
 *
 *     OrderChangeLinks::register('event_registration', fn (Order $order) => route(...));
 */
class OrderChangeLinks
{
    /** @var array<string, array{0: callable(Order): ?string, 1: string}> ref_type => [link, button label] */
    private static array $resolvers = [];

    public static function register(string $refType, callable $resolver, string $label = 'Change'): void
    {
        self::$resolvers[$refType] = [$resolver, $label];
    }

    /** @return array{url: string, label: string}|null */
    public static function for(Order $order): ?array
    {
        // By what the order is for (ref_type); orders made before that was set: by their source (e.g. "membership").
        [$resolver, $label] = self::$resolvers[(string) ($order->ref_type ?: $order->source)] ?? [null, null];
        $url = $resolver ? $resolver($order) : null;

        return $url ? ['url' => $url, 'label' => $label] : null;
    }
}
