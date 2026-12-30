<?php

namespace Iquesters\Payment\Support;

use Illuminate\Support\Collection;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Payment\Models\Payment;

/**
 * What an opened payment shows besides its row, ready to read, for the record component
 * "payment.details": what was expected and what was sent, the screenshot, who paid, the order.
 */
final class PaymentDetails
{
    /** Each status's badge: a variant of user-interface's badge component. */
    public const TONES = [
        Payment::STATUS_SUBMITTED => 'waiting',
        Payment::STATUS_VERIFIED => 'approved',
        Payment::STATUS_REJECTED => 'cancel',
    ];

    /** The colour of the part that matters most, by status. */
    private const COLOURS = [
        Payment::STATUS_SUBMITTED => 'warning',
        Payment::STATUS_VERIFIED => 'success',
        Payment::STATUS_REJECTED => 'danger',
    ];

    public static function of(Payment $payment): array
    {
        $payment->loadMissing(['order.lines', 'gatewayOrder', 'method']);
        $order = $payment->order;
        $money = fn ($value) => $payment->currency.' '.number_format((float) $value, 2);
        $proof = $payment->proof_path ? route('payment.payments.proof', $payment->uid, false) : null;
        $matches = $order && round((float) $payment->amount, 2) === round((float) $order->total, 2);

        return [
            'payment_colour' => self::COLOURS[$payment->status] ?? 'secondary',
            'paid_label' => $money($payment->amount),
            'paid_colour' => $matches || ! $order ? 'success' : 'danger',
            'order_status_label' => $order?->statusLabel(),
            'utr_number' => $payment->gatewayOrder ? null : $payment->utr,
            'gateway_id' => $payment->gatewayOrder ? $payment->utr : null,
            'note' => $payment->note,
            // Only a name of its own ("Alumni UPI"): "UPI" beside "Paid by UPI" says nothing.
            'method_label' => $payment->method?->label === $payment->kindLabel() ? null : $payment->method?->label,
            'sent_by_label' => self::person($payment->submitted_by),
            'checked_by_label' => $payment->verified_at ? self::person($payment->verified_by) : null,
            'checked_at_label' => LocalTime::show($payment->verified_at, 'datetime') ?: null,
            'buyer_name' => $order?->buyer_name,
            'buyer_phone' => $order?->buyer_phone,
            'buyer_email' => $order?->buyer_email,
            'proof_image' => $proof && $payment->isImage() ? $proof : null,
            'proof_file' => $proof && ! $payment->isImage() ? $proof : null,
            'proof_name' => $payment->proof_name ?: 'Open the file',
            'receipt_url' => $order?->isPaid() && (float) $order->total > 0 ? route('payment.receipt', $order->uid, false) : null,
            'online_lines' => self::online($payment, $money),
            'items' => $order ? $order->groupedLines()->map(fn (array $line) => [
                'name' => $line['quantity'].' × '.$line['description'],
                'total_label' => $money($line['total']),
            ])->values()->all() : [],
            'members_list' => $order ? self::members($order)->all() : [],
            'others' => $order ? self::others($payment, $money) : [],
        ];
    }

    /** Who did it; 0: the system (e.g. paid online). Empty: not known. */
    private static function person(int|string|null $userId): ?string
    {
        if ($userId === null || $userId === '') {
            return null;
        }
        if ((int) $userId === 0) {
            return 'The system';
        }
        $user = UserModel::query()->find($userId, ['id', 'name', 'email']);

        return $user ? ($user->name ?: $user->email) : 'An account that is gone';
    }

    /** Paid online: what the payer was charged, the fees, and what the organisation gets. */
    private static function online(Payment $payment, callable $money): array
    {
        $online = $payment->gatewayOrder;
        if (! $online) {
            return [];
        }
        $payer = $online->payerBearsFees();
        $fees = $payer ? 0 : (float) $online->gateway_fee + (float) $online->platform_fee;
        $line = fn (string $label, $value) => ['label' => $label, 'value' => '−'.$money($value)];

        return array_values(array_filter([
            ['label' => 'Paid by the person', 'value' => $money($online->amount)],
            $payer ? $line('Payment fee (paid by them)', $online->payer_fee) : $line('Payment fee with GST', $online->gateway_fee),
            ! $payer && (float) $online->platform_fee > 0 ? $line('Service fee with GST', $online->platform_fee) : null,
            (float) $online->refunded > 0 ? $line('Refunded', $online->refunded) : null,
            ['label' => 'The organisation gets', 'value' => $money((float) $online->order_amount - $fees - (float) $online->refunded)],
        ]));
    }

    /** What each member gave when asked (e.g. their batch), once per person: each line of a bundle carries it. */
    private static function members(Order $order): Collection
    {
        return $order->lines
            ->filter(fn ($line) => ! empty(((array) $line->meta)['member_details']['summary'] ?? null))
            ->map(fn ($line) => [
                'name' => ((array) $line->meta)['person'] ?? $line->description,
                'details' => ((array) $line->meta)['member_details']['summary'],
            ])
            ->unique(fn (array $member) => $member['name'].'|'.$member['details'])
            ->values();
    }

    /** Other payments sent for the same order (e.g. one rejected before this one). */
    private static function others(Payment $payment, callable $money): array
    {
        return Payment::query()->where('order_id', $payment->order_id)->where('id', '!=', $payment->id)->orderBy('id')->get()
            ->map(fn (Payment $other) => [
                'status_label' => $other->statusLabel(),
                'status_tone' => self::TONES[$other->status] ?? 'unknown',
                'amount' => $money($other->amount),
                'when' => LocalTime::show($other->created_at, 'shorttime') ?: null,
                'utr' => $other->utr,
                'reason' => $other->reason,
            ])->all();
    }
}
