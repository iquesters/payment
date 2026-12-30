<?php

namespace Iquesters\Payment;

use Iquesters\Payment\Support\PaymentActivity;
use Iquesters\Foundation\Activity\ActivityLog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Support\Facades\Event;
use Iquesters\Commerce\Events\OrderPaid;
use Iquesters\Foundation\Reporting\DashboardNumbers;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;
use Iquesters\Organisation\Support\PublicPage;
use Iquesters\Payment\Contracts\MoneyHold;
use Iquesters\Payment\Gateway\OnlineGateway;
use Iquesters\Payment\Gateway\RazorpayGateway;
use Iquesters\Payment\Listeners\MakeReceipt;
use Iquesters\Payment\Reports\MoneyReport;
use Iquesters\Payment\Reports\PaymentNumbers;
use Iquesters\Payment\Reports\PaymentsReport;
use Iquesters\Payment\Services\MoneyHolds;
use Iquesters\Payment\Support\AccountData;
use Iquesters\Payment\Support\Donations;
use Iquesters\Payment\Support\OrderChangeLinks;
use Iquesters\Payment\Support\PaymentForms;
use Iquesters\Payment\Support\PaymentNotifications;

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

        // Its numbers on the module's dashboard, and its reports (drawn by iquesters/report, if installed).
        $this->app->tag([PaymentNumbers::class], DashboardNumbers::TAG);
        $this->app->tag([PaymentsReport::class, MoneyReport::class], Report::TAG);
    }

    public function boot(): void
    {
        parent::boot();

        // Uids are UUIDv7 now (foundation Support\Uid): old links with their ULIDs still work.
        Uid::acceptLegacyFor('Iquesters\\Payment\\Http\\Controllers', '2026_12_09_000002_payment_uids_to_uuid7');

        // Merging accounts (foundation AccountLifecycle): payments move to the kept account.
        AccountData::register();

        // Its actions in the activity log, in words.
        ActivityLog::actions('payment', PaymentActivity::ACTIONS);

        // The payment settings form without online payments: built when opened.
        PaymentForms::registerLive();

        // Its messages (payment details received, confirmed, not accepted), when notifications is installed.
        PaymentNotifications::register();

        // Every paid order gets its receipt number at once, so the numbers follow the payments.
        Event::listen(OrderPaid::class, MakeReceipt::class);

        // While the site is closed for a database change, payers see that they are in line, and go on by themselves.
        PreventRequestsDuringMaintenance::except(['payment/checkout/*', 'payment/checkout-ready']);

        // A payment we weren't told about is asked for.
        $this->callAfterResolving(Schedule::class, fn (Schedule $schedule) => $schedule->command('payment:sync-online')->everyTenMinutes()->withoutOverlapping());

        // The organisation's public page (/o/{uid}): "Donate" (setting donation_label), when it has a donation on sale.
        if (class_exists(PublicPage::class)) {
            $page = app(PublicPage::class);
            $page->action('donate', fn ($organisation, $user) => Donations::product($organisation) ? [
                'label' => Donations::label(),
                'url' => PublicSite::route('payment.donate', $organisation->uid),
                'icon' => 'fa-heart',
                'variant' => 'outline',
                'note' => $user ? null : 'Sign in to give.',
            ] : null, 30);
        }

        // The pay page's "Change donation" (until they go on to pay): the donate form, filled in.
        OrderChangeLinks::register(Donations::SOURCE, fn ($order) => $order->organisation
            ? PublicSite::route('payment.donate', ['uid' => $order->organisation->uid, 'order' => $order->uid])
            : null, 'Change donation');

        // The Payments list's rows (resources/views/records/payment/summary): only with
        // iquesters/user-interface, which renders them.
        $registry = 'Iquesters\UserInterface\Support\RecordComponents';
        if (class_exists($registry)) {
            $components = $this->app->make($registry);
            $components->register('payment.summary', 'payment::records.payment.summary', 'summary', 'Payment (order, status badge, amount, UTR)');
            $components->register('payment.details', 'payment::records.payment.details', 'details', 'Payment with its proof, who paid and the order');
        }
    }
}
