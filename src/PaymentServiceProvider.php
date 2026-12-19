<?php

namespace Iquesters\Payment;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Iquesters\Commerce\Events\OrderPaid;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;
use Iquesters\Payment\Contracts\MoneyHold;
use Iquesters\Payment\Gateway\OnlineGateway;
use Iquesters\Payment\Gateway\RazorpayGateway;
use Iquesters\Payment\Listeners\MakeReceipt;
use Iquesters\Payment\Services\MoneyHolds;

class PaymentServiceProvider extends BaseServiceProvider
{
    // Routes, views, migrations, the seeder command and the conf are
    // auto-detected by BaseServiceProvider.

    public function register(): void
    {
        parent::register();

        // Who takes money online. Another gateway: another class here.
        $this->app->bind(OnlineGateway::class, RazorpayGateway::class);

        // What holds an order's money: the modules that tag a MoneyHold.
        $this->app->singleton(MoneyHolds::class, fn ($app) => new MoneyHolds(fn () => $app->tagged(MoneyHold::TAG)));
    }

    public function boot(): void
    {
        parent::boot();

        // Uids are UUIDv7 now (foundation Support\Uid): old links with their ULIDs still work.
        \Iquesters\Foundation\Support\Uid::acceptLegacyFor('Iquesters\\Payment\\Http\\Controllers', '2026_12_09_000002_payment_uids_to_uuid7');

        // Merging accounts (foundation AccountLifecycle): payments move to the kept account.
        \Iquesters\Payment\Support\AccountData::register();

        // Its messages (payment details received, confirmed, not accepted), when notifications is installed.
        \Iquesters\Payment\Support\PaymentNotifications::register();

        // Every paid order gets its receipt number at once, so the numbers follow the payments.
        Event::listen(OrderPaid::class, MakeReceipt::class);

        // A payment we weren't told about is asked for.
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('payment:sync-online')->everyTenMinutes()->withoutOverlapping());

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
