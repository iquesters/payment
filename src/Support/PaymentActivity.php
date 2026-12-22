<?php

namespace Iquesters\Payment\Support;

use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Models\PaymentMethod;
use Iquesters\Payment\Models\Withdrawal;
use Iquesters\Payment\Services\Receipts;

/**
 * What this module writes in the activity log (foundation ActivityLog): who confirmed a payment,
 * sent money or changed where it goes. Amounts, statuses and order numbers only: never a UTR, a
 * UPI ID, an account number, a key or a note.
 */
final class PaymentActivity
{
    public const ACTIONS = [
        'payment_sent' => 'Sent payment details',
        'payment_verified' => 'Confirmed a payment',
        'payment_rejected' => 'Did not accept a payment',
        'payment_recorded' => 'Recorded a payment',
        'paid_online' => 'Paid an order online',
        'online_refunded' => 'Refunded an online payment',
        'withdrawal_asked' => 'Asked for a withdrawal',
        'withdrawal_sending' => 'Started sending a withdrawal',
        'withdrawal_paid' => 'Marked a withdrawal as sent',
        'withdrawal_rejected' => 'Refused a withdrawal',
        'withdrawal_cancelled' => 'Cancelled a withdrawal',
        'payout_account_changed' => 'Changed where withdrawals are sent',
        'settings_changed' => 'Changed the payment settings',
        'online_settings_changed' => 'Changed the online payment settings',
    ];

    /** Only that they changed. */
    private const NAMES_ONLY = ['upi_id', 'payee_name', 'instructions', 'refund_policy', Receipts::META_NAME, Receipts::META_ADDRESS, Receipts::META_GSTIN];

    public static function payment(string $action, Payment $payment, ?int $by): void
    {
        ActivityLog::record("payment.{$action}", $payment, [
            'order' => $payment->order?->reference,
            'amount' => (string) $payment->amount,
            'kind' => $payment->kind,
        ], (int) $payment->organisation_id, $by);
    }

    public static function withdrawal(string $action, Withdrawal $withdrawal, int $by): void
    {
        ActivityLog::record("payment.withdrawal_{$action}", $withdrawal, [
            'reference' => $withdrawal->reference,
            'amount' => (string) $withdrawal->amount,
        ], (int) $withdrawal->organisation_id, $by);
    }

    /** @return array<string, mixed> an organisation's payment settings; take it before a save */
    public static function settings(Organisation $organisation): array
    {
        $methods = PaymentMethod::query()->where('organisation_id', $organisation->id)->get()->keyBy('kind');
        $upi = $methods[PaymentMethod::KIND_UPI] ?? null;
        $online = $methods[PaymentMethod::KIND_RAZORPAY] ?? null;
        $values = [
            'upi_enabled' => (bool) $upi?->is_active,
            'cash_enabled' => (bool) ($methods[PaymentMethod::KIND_CASH] ?? null)?->is_active,
            'online_enabled' => (bool) $online?->is_active,
            'fee_bearer' => $online?->fee_bearer,
            'utr_field' => $upi?->utr_field,
            'proof_field' => $upi?->proof_field,
            'upi_id' => $upi?->upi_id,
            'payee_name' => $upi?->payee_name,
            'instructions' => $upi?->instructions,
        ];
        $metas = $organisation->metaValues();
        foreach (['refund_policy', Receipts::META_NAME, Receipts::META_ADDRESS, Receipts::META_GSTIN, Receipts::META_GST_RATE, Receipts::META_SAC] as $key) {
            $values[$key] = ($metas[$key] ?? '') ?: null;
        }

        return $values;
    }

    /** @param  array<string, mixed>  $before  settings() before the save */
    public static function settingsChanged(Organisation $organisation, array $before, int $by): void
    {
        $changes = array_filter(
            array_map(fn ($old, $new) => [$old, $new], $before, $after = self::settings($organisation)),
            fn ($pair) => $pair[0] !== $pair[1]
        );
        $changes = array_combine(array_intersect_key(array_keys($after), $changes), $changes);
        self::changed('settings_changed', $organisation, $changes, (int) $organisation->id, $by);
    }

    /** @param  array<string, array{0: mixed, 1: mixed}>  $changes */
    private static function changed(string $action, Organisation $record, array $changes, int $organisationId, int $by): void
    {
        $shown = array_diff_key($changes, array_flip(self::NAMES_ONLY));
        $also = array_keys(array_diff_key($changes, $shown));
        $details = $also ? ['also_changed' => $also] : [];
        if ($shown) {
            ActivityLog::recordChange("payment.{$action}", $record, $shown, $details, $organisationId, $by);
        } elseif ($also) {
            ActivityLog::record("payment.{$action}", $record, $details, $organisationId, $by);
        }
    }
}
