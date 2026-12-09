<?php

namespace Iquesters\Payment;

use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;

class PaymentServiceProvider extends BaseServiceProvider
{
    // Routes, views, migrations, the seeder command and the conf are
    // auto-detected by BaseServiceProvider.

    public function boot(): void
    {
        parent::boot();

        // Uids are UUIDv7 now (foundation Support\Uid): old links with their ULIDs still work.
        \Iquesters\Foundation\Support\Uid::acceptLegacyFor('Iquesters\\Payment\\Http\\Controllers');

        // Merging accounts (foundation AccountLifecycle): payments move to the kept account.
        \Iquesters\Payment\Support\AccountData::register();

        // Its messages (payment details received, confirmed, not accepted), when notifications is installed.
        \Iquesters\Payment\Support\PaymentNotifications::register();

        // The organisation's public page (/o/{uid}): "Donate" (setting donation_label), when it has a donation on sale.
        if (class_exists(\Iquesters\Organisation\Support\PublicPage::class)) {
            $page = app(\Iquesters\Organisation\Support\PublicPage::class);
            $page->action('donate', fn ($organisation, $user) => \Iquesters\Payment\Support\Donations::product($organisation) ? [
                'label' => \Iquesters\Payment\Support\Donations::label(),
                'url' => PublicSite::route('payment.donate', $organisation->uid),
                'icon' => 'fa-heart',
                'variant' => 'outline',
                'note' => $user ? null : 'Sign in to give.',
            ] : null, 30);
        }

        // The pay page's "Change donation" (until they go on to pay): the donate form, filled in.
        \Iquesters\Payment\Support\OrderChangeLinks::register(\Iquesters\Payment\Support\Donations::SOURCE, fn ($order) => $order->organisation
            ? PublicSite::route('payment.donate', ['uid' => $order->organisation->uid, 'order' => $order->uid])
            : null, 'Change donation');

        // The Payments list's rows (resources/views/records/payment/summary): only with
        // iquesters/user-interface, which renders them.
        $registry = 'Iquesters\UserInterface\Support\RecordComponents';
        if (class_exists($registry)) {
            $this->app->make($registry)->register('payment.summary', 'payment::records.payment.summary', 'summary', 'Payment (order, status badge, amount, UTR)');
        }
    }
}
