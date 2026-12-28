<?php

namespace Iquesters\Payment\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Organisation\Models\OrganisationUserRole;
use Iquesters\Organisation\Support\OrganisationRoles;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Models\PayoutAccount;
use Iquesters\Payment\Models\Withdrawal;

/**
 * The messages of the payment module (foundation Support\Messages): payment details
 * received, payment verified, payment rejected… Each is sent on its hook, by
 * iquesters/notifications; without it nothing is sent. The wording is the
 * notifications module's template (editable per organisation); these are the defaults.
 */
class PaymentNotifications
{
    public static function register(): void
    {
        $variables = [
            'name' => 'Payer name',
            'organisation' => 'Organisation',
            'reference' => 'Order number',
            'amount' => 'Amount',
            'for' => 'What it pays for (e.g. the event)',
            'pay_url' => 'Pay page link',
        ];
        $sample = ['name' => 'Rahul Sen', 'organisation' => 'Riverside Alumni Association', 'reference' => 'ORD-0001', 'amount' => '₹1,900', 'for' => 'Annual Alumni Meet', 'pay_url' => url('/pay/01ABCDEFGHJKMNPQRSTVWXYZ00')];

        // To the buyer of the order it pays (nobody when that order is gone).
        $aboutPayment = [
            'to' => fn (Payment $payment) => self::buyer(self::order($payment)),
            'values' => fn (Payment $payment) => self::orderValues(self::order($payment)) + ['reason' => (string) ($payment->reason ?? '')],
        ];

        Messages::declare('payment.under_review', [
            'on' => 'payment.submitted',
            ...$aboutPayment,
            'label' => 'Payment details received',
            'description' => 'The payer sent the UTR and screenshot; the organisers will check them.',
            'module' => 'payment',
            'variables' => $variables,
            'sample' => $sample,
            'email' => [
                'subject' => 'We received your payment details for {{reference}}',
                'body' => "Dear {{name}},\n\nThank you: we received your payment details for **{{reference}}** ({{amount}}, {{for}}).\n\nThe organisers will check them against their bank statement and confirm by email. You can see the status any time on the [payment page]({{pay_url}}).\n\n{{organisation}}",
            ],
            'short' => ['text' => 'Thank you: we received your payment details for {{reference}} ({{amount}}). The organisers will check them and confirm.', 'link' => '{{pay_url}}'],
        ]);
        Messages::declare('payment.verified', [
            'on' => 'payment.verified',
            'when' => fn (Payment $payment) => ! self::isDonation($payment),
            ...$aboutPayment,
            'label' => 'Payment confirmed',
            'description' => 'The organisers verified the payment (or recorded it at the desk): the order is paid.',
            'module' => 'payment',
            'variables' => $variables,
            'sample' => $sample,
            'email' => [
                'subject' => 'Payment confirmed: {{reference}}',
                'body' => "Dear {{name}},\n\nYour payment of **{{amount}}** for **{{reference}}** ({{for}}) is confirmed. Thank you!\n\n[See your order]({{pay_url}})\n\n{{organisation}}",
            ],
            'short' => ['text' => 'Your payment of {{amount}} for {{reference}} is confirmed. Thank you, you\'re all set!', 'link' => '{{pay_url}}'],
            'recommended' => ['email', 'whatsapp'],
        ]);
        Messages::declare('payment.donation_due', [
            'on' => 'payment.donation.placed',
            'to' => fn (Order $order) => self::buyer($order),
            'values' => fn (Order $order, array $data) => self::orderValues($order) + ['changed' => $data['changed'] ? 'Your donation is now updated. ' : ''],
            'label' => 'Donation: please pay',
            'description' => 'Someone chose to donate (Donate on the organisation page), or changed the amount: the amount and the pay link.',
            'module' => 'payment',
            'variables' => $variables + ['changed' => 'Says the donation was changed (empty the first time)'],
            'sample' => ['for' => 'Donation to Riverside Alumni Association', 'amount' => '₹1,000', 'changed' => ''] + $sample,
            'email' => [
                'subject' => 'Your donation to {{organisation}}: please pay {{amount}}',
                'body' => "Dear {{name}},\n\nThank you for choosing to support **{{organisation}}**! {{changed}}Your donation of **{{amount}}** (reference **{{reference}}**) is waiting for payment.\n\n[Pay now]({{pay_url}})\n\nPay by UPI on that page, then send the transaction ID (UTR); we email you once the organisers confirm it.\n\n{{organisation}}",
            ],
            'short' => ['text' => 'Thank you for choosing to support {{organisation}}! Your donation of {{amount}} (reference {{reference}}) is waiting for payment.', 'link' => '{{pay_url}}'],
            'recommended' => ['email'],
        ]);
        Messages::declare('payment.donation_received', [
            'on' => 'payment.verified',
            'when' => fn (Payment $payment) => self::isDonation($payment),
            ...$aboutPayment,
            'label' => 'Donation received',
            'description' => 'The organisers verified a donation (Donate on the organisation page): thank the donor. Sent instead of "Payment confirmed" for donations.',
            'module' => 'payment',
            'variables' => $variables,
            'sample' => ['for' => 'Donation to Riverside Alumni Association', 'amount' => '₹1,000'] + $sample,
            'email' => [
                'subject' => 'Thank you for your donation to {{organisation}}',
                'body' => 'Dear {{name}},

Your donation of **{{amount}}** to **{{organisation}}** has been received. Thank you for your support!

Reference: **{{reference}}**. Please keep this email for your records.

[See your donation]({{pay_url}})

With gratitude,
{{organisation}}',
            ],
            'short' => ['text' => 'Thank you for your donation of {{amount}} to {{organisation}} (reference {{reference}}). It is received.', 'link' => '{{pay_url}}'],
            'recommended' => ['email'],
        ]);
        $withdrawal = ['name' => 'Name', 'organisation' => 'Organisation', 'reference' => 'Withdrawal number', 'amount' => 'Amount', 'money_url' => 'Money page link'];
        $withdrawalSample = ['name' => 'Rahul Sen', 'organisation' => 'Riverside Alumni Association', 'reference' => 'WD-0001', 'amount' => '₹25,000', 'money_url' => url('/payment/money')];
        $withdrawalValues = fn (Withdrawal $withdrawal, array $data, array $person) => [
            'name' => (string) $person['name'],
            'organisation' => (string) $withdrawal->organisation?->name,
            'reference' => (string) $withdrawal->reference,
            'amount' => Money::format($withdrawal->amount),
            'result' => match ($withdrawal->status) {
                Withdrawal::STATUS_PAID => 'has been sent to '.(((array) $withdrawal->payout)['label'] ?? 'your account').' (bank reference '.$withdrawal->transfer_reference.')',
                Withdrawal::STATUS_REJECTED => 'was not approved: '.$withdrawal->reason,
                default => 'is waiting',
            },
            'money_url' => Route::has('payment.money.index') ? route('payment.money.index') : '',
        ];
        Messages::declare('payment.withdrawal_asked', [
            'on' => 'payment.withdrawal.asked',
            'to' => fn () => self::people(UserModel::query()->whereHas('roles', fn ($q) => $q->where('name', 'super-admin'))),
            'values' => $withdrawalValues,
            'label' => 'Withdrawal asked (to super-admins)',
            'description' => 'An organisation asks for the money it collected online: send it, then mark it paid.',
            'module' => 'payment',
            'variables' => $withdrawal,
            'sample' => $withdrawalSample,
            'email' => [
                'subject' => 'Withdrawal asked: {{organisation}}, {{amount}}',
                'body' => "Dear {{name}},\n\n**{{organisation}}** asks for **{{amount}}** (withdrawal **{{reference}}**).\n\nSend it, then mark it paid under [Withdrawals]({{money_url}}).",
            ],
            'recommended' => ['email'],
        ]);
        Messages::declare('payment.payout_changed', [
            'on' => 'payment.payout_account.changed',
            'to' => fn (PayoutAccount $account, array $data) => self::adminsAnd($data['by'], $account),
            'values' => fn (PayoutAccount $account, array $data, array $person) => [
                'name' => (string) $person['name'],
                'organisation' => (string) $data['organisation']->name,
                'account' => $account->label,
                'changed_by' => (string) $data['by']->name,
                'pause' => $account->isPaused() ? 'To keep your money safe, nothing can be withdrawn until '.LocalTime::show($account->paused_until, 'datetime').'.' : '',
                'money_url' => Route::has('payment.money.show') ? route('payment.money.show', $data['organisation']->uid) : '',
            ],
            'ref' => fn (PayoutAccount $account, array $data) => $data['organisation'],
            'label' => 'Bank details changed (to the organisation\'s admins)',
            'description' => 'Where an organisation\'s money is sent was changed: withdrawals wait a while, so an admin who didn\'t expect it can say so.',
            'module' => 'payment',
            'variables' => ['name' => 'Name', 'organisation' => 'Organisation', 'account' => 'The new account', 'changed_by' => 'Who changed it', 'pause' => 'Until when withdrawals wait', 'money_url' => 'Money page link'],
            'sample' => ['name' => 'Rahul Sen', 'organisation' => 'Riverside Alumni Association', 'account' => 'Account ••••1234 (HDFC0001234)', 'changed_by' => 'Tara Das', 'pause' => 'To keep your money safe, nothing can be withdrawn until 13 Dec 2026, 10:00.', 'money_url' => url('/payment/money')],
            'email' => [
                'subject' => 'Bank details changed: {{organisation}}',
                'body' => "Dear {{name}},\n\n{{changed_by}} changed where the money of **{{organisation}}** is sent. It now goes to **{{account}}**.\n\n{{pause}}\n\nIf this is a surprise, check the [Money page]({{money_url}}) and contact us right away.",
            ],
            'recommended' => ['email'],
        ]);
        Messages::declare('payment.withdrawal_handled', [
            'on' => ['payment.withdrawal.paid', 'payment.withdrawal.rejected'],
            // Whoever asked for it.
            'to' => fn (Withdrawal $withdrawal) => self::people(UserModel::query()->whereKey((int) $withdrawal->requested_by)),
            'values' => $withdrawalValues,
            'label' => 'Withdrawal sent or refused',
            'description' => 'The money an organisation asked for was sent, or the request was refused.',
            'module' => 'payment',
            'variables' => $withdrawal + ['result' => 'What happened'],
            'sample' => $withdrawalSample + ['result' => 'has been sent to Account ••••1234 (bank reference 412345678901)'],
            'email' => [
                'subject' => 'Your withdrawal {{reference}} of {{amount}}',
                'body' => "Dear {{name}},\n\nThe withdrawal **{{reference}}** of **{{amount}}** for **{{organisation}}** {{result}}.\n\n[See your money]({{money_url}})",
            ],
            'recommended' => ['email'],
        ]);
        Messages::declare('payment.rejected', [
            'on' => 'payment.rejected',
            ...$aboutPayment,
            'label' => 'Payment not accepted',
            'description' => 'The organisers rejected the payment details; the payer can send them again.',
            'module' => 'payment',
            'variables' => $variables + ['reason' => 'Why it was not accepted'],
            'sample' => $sample + ['reason' => 'Not in the bank statement yet'],
            'email' => [
                'subject' => 'Payment for {{reference}} not accepted',
                'body' => "Dear {{name}},\n\nThe payment details you sent for **{{reference}}** ({{amount}}) were not accepted:\n\n> {{reason}}\n\nPlease check and [send the details again]({{pay_url}}). If you have already paid, reply to this email.\n\n{{organisation}}",
            ],
            'short' => ['text' => 'The payment details for {{reference}} ({{amount}}) were not accepted: {{reason}}. Please check and send them again.', 'link' => '{{pay_url}}'],
            'recommended' => ['email', 'whatsapp'],
        ]);
    }

    /** The order it pays, as it is now. */
    private static function order(Payment $payment): ?Order
    {
        return $payment->order()->with('organisation')->first();
    }

    /** A donation (Donate on the organisation's page) gets a thank-you instead of "Payment confirmed". */
    private static function isDonation(Payment $payment): bool
    {
        return self::order($payment)?->source === Donations::SOURCE;
    }

    /** The order's buyer; with none, nobody. */
    private static function buyer(?Order $order): array
    {
        return $order ? [
            'email' => $order->buyer_email ?: self::account($order)?->email,
            'name' => $order->buyer_name ?: self::account($order)?->name,
            // For WhatsApp, where the app sends this message by WhatsApp too.
            'phone' => $order->buyer_phone,
            'user_id' => $order->user_id,
        ] : [];
    }

    private static function orderValues(Order $order): array
    {
        return [
            'name' => $order->buyer_name ?: (self::account($order)?->name ?? ''),
            'organisation' => $order->organisation?->name ?? '',
            'reference' => $order->reference,
            'amount' => ($order->currency === 'INR' ? '₹' : $order->currency.' ').number_format((float) $order->total, 2),
            'for' => (string) ($order->notes ?? ''),
            'pay_url' => Route::has('payment.pay') ? PublicSite::route('payment.pay', $order->uid) : '',
        ];
    }

    private static function account(Order $order): ?object
    {
        return $order->user_id ? DB::table('users')->where('id', $order->user_id)->first(['name', 'email']) : null;
    }

    /** Every admin of the organisation, and whoever changed where its money is sent. */
    private static function adminsAnd($by, PayoutAccount $account): array
    {
        if (! OrganisationRoles::available()) {
            return [];
        }
        $admins = OrganisationUserRole::query()->where('organisation_id', $account->organisation_id)->where('role', OrganisationUserRole::ROLE_ORG_ADMIN)->where('status', 'active')->pluck('user_id');

        return self::people(UserModel::query()->whereIn('id', $admins->push($by->getAuthIdentifier())->unique()->all()));
    }

    /** @return list<array{email: ?string, name: ?string, user_id: int}> */
    private static function people($users): array
    {
        return $users->get(['id', 'name', 'email'])->map(fn ($user) => ['email' => $user->email, 'name' => $user->name, 'user_id' => $user->id])->all();
    }
}
