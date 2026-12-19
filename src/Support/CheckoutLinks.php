<?php

namespace Iquesters\Payment\Support;

use Illuminate\Support\Facades\URL;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Support\PublicSite;

/**
 * The link to an order's online payment page. Signed, so it works without
 * signing in on this site (the apps and the public site send people here) and
 * where it goes back to can't be changed. Only the order's payer gets one.
 */
final class CheckoutLinks
{
    public const MINUTES = 60;

    public static function for(Order $order, ?string $return = null): string
    {
        // Signed without the host, so it holds behind a proxy too.
        return url(URL::temporarySignedRoute('payment.checkout', now()->addMinutes(self::MINUTES), array_filter([
            'uid' => $order->uid,
            'return' => self::safeReturn($return),
        ]), false));
    }

    /**
     * Where to go after paying: a path here, a page of this site or of the public
     * site, or an app's own link (myapp://…). Anything else is dropped.
     */
    public static function safeReturn(?string $return): ?string
    {
        $return = trim((string) $return);
        if ($return === '' || mb_strlen($return) > 500 || preg_match('/[\x00-\x20\\\\]/', $return)) {
            return null;
        }
        if (str_starts_with($return, '/')) {
            return str_starts_with($return, '//') ? null : $return;
        }
        $scheme = strtolower((string) parse_url($return, PHP_URL_SCHEME));
        if (in_array($scheme, ['http', 'https'], true)) {
            foreach (array_filter([url('/'), PublicSite::base()]) as $site) {
                $site = rtrim($site, '/');
                if ($return === $site || str_starts_with($return, $site.'/')) {
                    return $return;
                }
            }

            return null;
        }

        // An app's own scheme; never one a browser runs or reads files with.
        return preg_match('/^[a-z][a-z0-9+.-]{1,30}:\/\//', $return) && ! in_array($scheme, ['javascript', 'data', 'vbscript', 'file', 'intent', 'blob', 'about', 'content'], true)
            ? $return
            : null;
    }
}
