<?php

namespace Iquesters\Payment\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Models\OrganisationUserRole;
use Iquesters\Organisation\Support\OrganisationRoles;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Models\PayoutAccount;
use Iquesters\Payment\Models\Withdrawal;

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
            'whatsapp' => ['text' => 'Thank you: we received your payment details for {{reference}} ({{amount}}). The organisers will check them and confirm.', 'link' => '{{pay_url}}'],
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
            // By WhatsApp too where the app lists it (notifications setting whatsapp_types).
            'whatsapp' => ['text' => 'Your payment of {{amount}} for {{reference}} is confirmed. Thank you, you\'re all set!', 'link' => '{{pay_url}}', 'recommended' => true],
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
            'whatsapp' => ['text' => 'Thank you for choosing to support {{organisation}}! Your donation of {{amount}} (reference {{reference}}) is waiting for payment.', 'link' => '{{pay_url}}'],
        ]);
        $types->register('payment.donation_received', [
            'label' => 'Donation received',
            'description' => 'The organisers verified a donation (Donate on the organisation page): thank the donor. Sent instead of "Payment confirmed" for donations.',
            'module' => 'payment',
            'variables' => $variables,
            'sample' => ['for' => 'Donation to Riverside Alumni Association', 'amount' => '₹1,000'] + $sample,
            'defaults' => ['email' => [
                'subject' => 'Thank you for your donation to {{organisation}}',
                'body' => 'Dear {{name}},

Your donation of **{{amount}}** to **{{organisation}}** has been received. Thank you for your support!

Reference: **{{reference}}**. Please keep this email for your records.

[See your donation]({{pay_url}})

With gratitude,
{{organisation}}',
            ]],
            'whatsapp' => ['text' => 'Thank you for your donation of {{amount}} to {{organisation}} (reference {{reference}}). It is received.', 'link' => '{{pay_url}}'],
        ]);
        $withdrawal = ['name' => 'Name', 'organisation' => 'Organisation', 'reference' => 'Withdrawal number', 'amount' => 'Amount', 'money_url' => 'Money page link'];
        $withdrawalSample = ['name' => 'Rahul Sen', 'organisation' => 'Riverside Alumni Association', 'reference' => 'WD-0001', 'amount' => '₹25,000', 'money_url' => url('/payment/money')];
        $types->register('payment.withdrawal_asked', [
            'label' => 'Withdrawal asked (to super-admins)',
            'description' => 'An organisation asks for the money it collected online: send it, then mark it paid.',
            'module' => 'payment',
            'variables' => $withdrawal,
            'sample' => $withdrawalSample,
            'defaults' => ['email' => [
                'subject' => 'Withdrawal asked: {{organisation}}, {{amount}}',
                'body' => "Dear {{name}},\n\n**{{organisation}}** asks for **{{amount}}** (withdrawal **{{reference}}**).\n\nSend it, then mark it paid under [Withdrawals]({{money_url}}).",
            ]],
        ]);
        $types->register('payment.payout_changed', [
            'label' => 'Bank details changed (to the organisation\'s admins)',
            'description' => 'Where an organisation\'s money is sent was changed: withdrawals wait a while, so an admin who didn\'t expect it can say so.',
            'module' => 'payment',
            'variables' => ['name' => 'Name', 'organisation' => 'Organisation', 'account' => 'The new account', 'changed_by' => 'Who changed it', 'pause' => 'Until when withdrawals wait', 'money_url' => 'Money page link'],
            'sample' => ['name' => 'Rahul Sen', 'organisation' => 'Riverside Alumni Association', 'account' => 'Account ••••1234 (HDFC0001234)', 'changed_by' => 'Tara Das', 'pause' => 'To keep your money safe, nothing can be withdrawn until 13 Dec 2026, 10:00.', 'money_url' => url('/payment/money')],
            'defaults' => ['email' => [
                'subject' => 'Bank details changed: {{organisation}}',
                'body' => "Dear {{name}},\n\n{{changed_by}} changed where the money of **{{organisation}}** is sent. It now goes to **{{account}}**.\n\n{{pause}}\n\nIf this is a surprise, check the [Money page]({{money_url}}) and contact us right away.",
            ]],
        ]);
        $types->register('payment.withdrawal_handled', [
            'label' => 'Withdrawal sent or refused',
            'description' => 'The money an organisation asked for was sent, or the request was refused.',
            'module' => 'payment',
            'variables' => $withdrawal + ['result' => 'What happened'],
            'sample' => $withdrawalSample + ['result' => 'has been sent to Account ••••1234 (bank reference 412345678901)'],
            'defaults' => ['email' => [
                'subject' => 'Your withdrawal {{reference}} of {{amount}}',
                'body' => "Dear {{name}},\n\nThe withdrawal **{{reference}}** of **{{amount}}** for **{{organisation}}** {{result}}.\n\n[See your money]({{money_url}})",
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
            'whatsapp' => ['text' => 'The payment details for {{reference}} ({{amount}}) were not accepted: {{reason}}. Please check and send them again.', 'link' => '{{pay_url}}', 'recommended' => true],
        ]);
    }

    /** Every admin of the organisation: where its money is sent was set or changed. */
    public static function payoutAccountChanged(Organisation $organisation, PayoutAccount $account, $by): void
    {
        if (! self::available() || ! OrganisationRoles::available()) {
            return;
        }
        $ids = OrganisationUserRole::query()->where('organisation_id', $organisation->id)->where('role', OrganisationUserRole::ROLE_ORG_ADMIN)->where('status', 'active')->pluck('user_id');
        foreach (UserModel::query()->whereIn('id', $ids->push($by->getAuthIdentifier())->unique()->all())->get(['id', 'name', 'email']) as $admin) {
            (self::SENDER)::send('payment.payout_changed', $organisation->id, ['email' => $admin->email, 'name' => $admin->name, 'user_id' => $admin->id], [
                'name' => (string) $admin->name,
                'organisation' => (string) $organisation->name,
                'account' => $account->label,
                'changed_by' => (string) $by->name,
                'pause' => $account->isPaused() ? 'To keep your money safe, nothing can be withdrawn until '.LocalTime::show($account->paused_until, 'datetime').'.' : '',
                'money_url' => Route::has('payment.money.show') ? route('payment.money.show', $organisation->uid) : '',
            ], $organisation);
        }
    }

    /** The operator (super-admins): an organisation asks for its money. */
    public static function withdrawalAsked(Withdrawal $withdrawal): void
    {
        if (! self::available()) {
            return;
        }
        $admins = UserModel::query()->whereHas('roles', fn ($q) => $q->where('name', 'super-admin'))->get(['id', 'name', 'email']);
        foreach ($admins as $admin) {
            self::aboutWithdrawal('payment.withdrawal_asked', $withdrawal, $admin);
        }
    }

    /** Whoever asked: the money was sent, or the request refused. */
    public static function withdrawalHandled(Withdrawal $withdrawal): void
    {
        $who = self::available() && $withdrawal->requested_by ? UserModel::query()->find($withdrawal->requested_by, ['id', 'name', 'email']) : null;
        if ($who) {
            self::aboutWithdrawal('payment.withdrawal_handled', $withdrawal, $who);
        }
    }

    private static function aboutWithdrawal(string $type, Withdrawal $withdrawal, $person): void
    {
        (self::SENDER)::send($type, $withdrawal->organisation_id, ['email' => $person->email, 'name' => $person->name, 'user_id' => $person->id], [
            'name' => (string) $person->name,
            'organisation' => (string) $withdrawal->organisation?->name,
            'reference' => (string) $withdrawal->reference,
            'amount' => Money::format($withdrawal->amount),
            'result' => match ($withdrawal->status) {
                Withdrawal::STATUS_PAID => 'has been sent to '.(((array) $withdrawal->payout)['label'] ?? 'your account').' (bank reference '.$withdrawal->transfer_reference.')',
                Withdrawal::STATUS_REJECTED => 'was not approved: '.$withdrawal->reason,
                default => 'is waiting',
            },
            'money_url' => Route::has('payment.money.index') ? route('payment.money.index') : '',
        ], $withdrawal);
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
    public static function donationMade(Order $order, bool $changed = false): void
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
        $buyer = $order->user_id ? DB::table('users')->where('id', $order->user_id)->first(['name', 'email']) : null;

        (self::SENDER)::send($type, $order->organisation_id, [
            'email' => $order->buyer_email ?: $buyer?->email,
            'name' => $order->buyer_name ?: $buyer?->name,
            // For WhatsApp, where the app sends this message by WhatsApp too.
            'phone' => $order->buyer_phone,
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
