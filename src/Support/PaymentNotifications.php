<?php

namespace Iquesters\Payment\Support;

use Iquesters\Foundation\Support\PublicSite;
use Illuminate\Support\Facades\Route;
use Iquesters\Payment\Models\Payment;

/**
 * The messages the payment module sends, when iquesters/notifications is
 * installed (without it nothing is sent): payment details received, payment
 * verified, payment rejected. The wording is the notifications module's
 * template (editable per organisation); these are the defaults.
 */
class PaymentNotifications
{
    private const TYPES = 'Iquesters\Notifications\Support\NotificationTypes';

    private const SENDER = 'Iquesters\Notifications\Notifications';

    public static function available(): bool
    {
        return class_exists(self::TYPES) && class_exists(self::SENDER);
    }

    public static function register(): void
    {
        if (! self::available()) {
            return;
        }
        $variables = [
            'name' => 'Payer name',
            'organisation' => 'Organisation',
            'reference' => 'Order number',
            'amount' => 'Amount',
            'for' => 'What it pays for (e.g. the event)',
            'pay_url' => 'Pay page link',
        ];
        $sample = ['name' => 'Rahul Sen', 'organisation' => 'Riverside Alumni Association', 'reference' => 'ORD-0001', 'amount' => '₹1,900', 'for' => 'Annual Alumni Meet', 'pay_url' => url('/pay/01ABCDEFGHJKMNPQRSTVWXYZ00')];
        $types = app(self::TYPES);

        $types->register('payment.under_review', [
            'label' => 'Payment details received',
            'description' => 'The payer sent the UTR and screenshot; the organisers will check them.',
            'module' => 'payment',
            'variables' => $variables,
            'sample' => $sample,
            'defaults' => ['email' => [
                'subject' => 'We received your payment details for {{reference}}',
                'body' => "Dear {{name}},\n\nThank you: we received your payment details for **{{reference}}** ({{amount}}, {{for}}).\n\nThe organisers will check them against their bank statement and confirm by email. You can see the status any time on the [payment page]({{pay_url}}).\n\n{{organisation}}",
            ]],
        ]);
        $types->register('payment.verified', [
            'label' => 'Payment confirmed',
            'description' => 'The organisers verified the payment (or recorded it at the desk): the order is paid.',
            'module' => 'payment',
            'variables' => $variables,
            'sample' => $sample,
            'defaults' => ['email' => [
                'subject' => 'Payment confirmed: {{reference}}',
                'body' => "Dear {{name}},\n\nYour payment of **{{amount}}** for **{{reference}}** ({{for}}) is confirmed. Thank you!\n\n[See your order]({{pay_url}})\n\n{{organisation}}",
            ]],
        ]);
        $types->register('payment.donation_due', [
            'label' => 'Donation: please pay',
            'description' => 'Someone chose to donate (Donate on the organisation page), or changed the amount: the amount and the pay link.',
            'module' => 'payment',
            'variables' => $variables + ['changed' => 'Says the donation was changed (empty the first time)'],
            'sample' => ['for' => 'Donation to Riverside Alumni Association', 'amount' => '₹1,000', 'changed' => ''] + $sample,
            'defaults' => ['email' => [
                'subject' => 'Your donation to {{organisation}}: please pay {{amount}}',
                'body' => "Dear {{name}},\n\nThank you for choosing to support **{{organisation}}**! {{changed}}Your donation of **{{amount}}** (reference **{{reference}}**) is waiting for payment.\n\n[Pay now]({{pay_url}})\n\nPay by UPI on that page, then send the transaction ID (UTR); we email you once the organisers confirm it.\n\n{{organisation}}",
            ]],
        ]);
        $types->register('payment.donation_received', [
            'label' => 'Donation received',
            'description' => 'The organisers verified a donation (Donate on the organisation page): thank the donor. Sent instead of "Payment confirmed" for donations.',
            'module' => 'payment',
            'variables' => $variables,
            'sample' => ['for' => 'Donation to Riverside Alumni Association', 'amount' => '₹1,000'] + $sample,
            'defaults' => ['email' => [
                'subject' => 'Thank you for your donation to {{organisation}}',
                'body' => "Dear {{name}},

Your donation of **{{amount}}** to **{{organisation}}** has been received. Thank you for your support!

Reference: **{{reference}}**. Please keep this email for your records.

[See your donation]({{pay_url}})

With gratitude,
{{organisation}}",
            ]],
        ]);
        $types->register('payment.rejected', [
            'label' => 'Payment not accepted',
            'description' => 'The organisers rejected the payment details; the payer can send them again.',
            'module' => 'payment',
            'variables' => $variables + ['reason' => 'Why it was not accepted'],
            'sample' => $sample + ['reason' => 'Not in the bank statement yet'],
            'defaults' => ['email' => [
                'subject' => 'Payment for {{reference}} not accepted',
                'body' => "Dear {{name}},\n\nThe payment details you sent for **{{reference}}** ({{amount}}) were not accepted:\n\n> {{reason}}\n\nPlease check and [send the details again]({{pay_url}}). If you have already paid, reply to this email.\n\n{{organisation}}",
            ]],
        ]);
    }

    /** Send one of the payment messages to the order's buyer. */
    public static function send(string $type, Payment $payment): void
    {
        $order = $payment->order()->with('organisation')->first();
        if (! $order) {
            return;
        }
        // A donation (Donate on the organisation's page), confirmed: a thank-you instead of "Payment confirmed".
        if ($type === 'payment.verified' && $order->source === Donations::SOURCE) {
            $type = 'payment.donation_received';
        }
        self::toBuyer($type, $order, ['reason' => (string) ($payment->reason ?? '')], $payment);
    }

    /** A donation was made (or its amount changed) and waits for payment: the amount and the pay link. */
    public static function donationMade(\Iquesters\Commerce\Models\Order $order, bool $changed = false): void
    {
        self::toBuyer('payment.donation_due', $order->loadMissing('organisation'), [
            'changed' => $changed ? 'Your donation is now updated. ' : '',
        ], $order);
    }

    /** One of these messages to the order's buyer. */
    private static function toBuyer(string $type, $order, array $extra, $subject): void
    {
        if (! self::available()) {
            return;
        }
        $money = ($order->currency === 'INR' ? '₹' : $order->currency.' ').number_format((float) $order->total, 2);
        $buyer = $order->user_id ? \Illuminate\Support\Facades\DB::table('users')->where('id', $order->user_id)->first(['name', 'email']) : null;

        (self::SENDER)::send($type, $order->organisation_id, [
            'email' => $order->buyer_email ?: $buyer?->email,
            'name' => $order->buyer_name ?: $buyer?->name,
            'user_id' => $order->user_id,
        ], [
            'name' => $order->buyer_name ?: ($buyer?->name ?? ''),
            'organisation' => $order->organisation?->name ?? '',
            'reference' => $order->reference,
            'amount' => $money,
            'for' => (string) ($order->notes ?? ''),
            'pay_url' => Route::has('payment.pay') ? PublicSite::route('payment.pay', $order->uid) : '',
        ] + $extra, $subject);
    }
}
