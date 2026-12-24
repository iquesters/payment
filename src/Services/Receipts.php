<?php

namespace Iquesters\Payment\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Payment\Models\GatewayOrder;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Models\Receipt;

/**
 * The receipt of a paid order: numbered per organisation and financial year
 * (RCT-2627-0001), with the organisation's name, address and GSTIN from its
 * payment settings. An organisation that sets a GST rate gives tax invoices
 * (INV-2627-0001): its prices include GST, except donations.
 */
class Receipts
{
    use Loggable;

    /** The organisation's settings (metas). */
    public const META_NAME = 'receipt_name';

    public const META_ADDRESS = 'receipt_address';

    public const META_GSTIN = 'receipt_gstin';

    public const META_GST_RATE = 'receipt_gst_rate';

    public const META_SAC = 'receipt_sac';

    public const GSTIN_PATTERN = '/^\d{2}[A-Z]{5}\d{4}[A-Z][A-Z\d]Z[A-Z\d]$/';

    public function __construct(private OrderService $orders) {}

    /** The order's receipt, made the first time; null when there is none (not paid, or nothing was paid). */
    public function for(Order $order): ?Receipt
    {
        if (! $order->isPaid() || (float) $order->total <= 0) {
            return null;
        }
        $existing = Receipt::query()->where('order_id', $order->id)->first();
        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($order) {
            // Locked: two people opening it together make one receipt.
            $order = Order::query()->with(['lines', 'organisation'])->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $existing = Receipt::query()->where('order_id', $order->id)->first();
            if ($existing) {
                return $existing;
            }
            $seller = $this->seller($order->organisation);
            // A tax invoice only when something taxable was sold: a donation alone gets a receipt.
            $taxable = $order->lines->contains(fn ($l) => $l->product_type !== 'donation' && (float) $l->line_total > 0);
            $invoice = $seller['gstin'] !== '' && $seller['gst_rate'] > 0 && $taxable;
            $paidAt = Carbon::instance($order->paid_at ?? now())->timezone('Asia/Kolkata');

            // As it is today: a later change of the organisation's details doesn't change it.
            $tax = $invoice ? $this->tax($order, $seller['gst_rate']) : null;
            $payment = $this->payment($order);
            $receipt = Receipt::create([
                'organisation_id' => $order->organisation_id,
                'order_id' => $order->id,
                'number' => $this->orders->nextReference($order->organisation, ($invoice ? 'INV-' : 'RCT-').self::financialYear($paidAt)),
                'issued_at' => now(),
                'title' => $invoice ? 'Tax invoice' : 'Receipt',
                'seller_name' => $seller['name'],
                'seller_address' => $seller['address'] ?: null,
                'seller_gstin' => $seller['gstin'] ?: null,
                'seller_gst_rate' => $seller['gst_rate'],
                'seller_sac' => $seller['sac'] ?: null,
                'subtotal' => (float) $order->subtotal,
                'discount' => (float) $order->discount_total,
                'total' => (float) $order->total,
                'tax_rate' => $tax['rate'] ?? null,
                'tax_taxable' => $tax['taxable'] ?? null,
                'tax_cgst' => $tax['cgst'] ?? null,
                'tax_sgst' => $tax['sgst'] ?? null,
                'paid_how' => $payment['how'],
                'paid_reference' => $payment['reference'],
                'payer_fee' => $payment['fee'],
                'paid_on' => $payment['paid_on'] ?? $paidAt->toDateString(),
            ]);
            foreach ($order->groupedLines()->values() as $sort => $line) {
                $receipt->lines()->create(['description' => mb_substr($line['description'], 0, 500), 'quantity' => $line['quantity'], 'total' => $line['total'], 'full' => $line['full'], 'sort' => $sort]);
            }
            static::logInfo('Receipt made', ['order' => $order->reference, 'receipt' => $receipt->number]);

            return $receipt;
        });
    }

    /** A link to it that works for a while without signing in (the apps, the public site). */
    public function link(Order $order): ?string
    {
        return $order->isPaid() && (float) $order->total > 0
            ? url(URL::temporarySignedRoute('payment.receipt', now()->addDay(), ['uid' => $order->uid], false))
            : null;
    }

    /** @return array{name: string, address: string, gstin: string, gst_rate: float, sac: string} */
    public function seller(Organisation $organisation): array
    {
        return [
            'name' => trim((string) $organisation->getMetaValue(self::META_NAME)) ?: (string) $organisation->name,
            'address' => trim((string) $organisation->getMetaValue(self::META_ADDRESS)),
            'gstin' => strtoupper(trim((string) $organisation->getMetaValue(self::META_GSTIN))),
            'gst_rate' => (float) $organisation->getMetaValue(self::META_GST_RATE),
            'sac' => trim((string) $organisation->getMetaValue(self::META_SAC)),
        ];
    }

    /** April 2026 to March 2027 is "2627". */
    public static function financialYear(Carbon $date): string
    {
        $start = $date->month >= 4 ? $date->year : $date->year - 1;

        return sprintf('%02d%02d', $start % 100, ($start + 1) % 100);
    }

    /** The GST inside the prices (donations have none). */
    private function tax(Order $order, float $rate): array
    {
        $with = round((float) $order->lines->reject(fn ($l) => $l->product_type === 'donation')->sum(fn ($l) => (float) $l->line_total), 2);
        $taxable = round($with / (1 + $rate / 100), 2);
        $gst = round($with - $taxable, 2);
        $half = round($gst / 2, 2);

        return ['rate' => $rate, 'taxable' => $taxable, 'cgst' => $half, 'sgst' => round($gst - $half, 2)];
    }

    /** How it was paid: {how, reference, fee (added for the payer), paid_on (the day an admin recorded it for, else null)}. */
    private function payment(Order $order): array
    {
        $payment = Payment::query()->where('order_id', $order->id)->where('status', Payment::STATUS_VERIFIED)->latest('id')->first();
        $online = $payment ? GatewayOrder::query()->where('payment_id', $payment->id)->first() : null;

        return [
            'how' => $payment?->kindLabel(),
            'reference' => $payment?->utr,
            'fee' => (float) ($online?->payer_fee ?? 0),
            // Recorded by an admin (PaymentService::markPaid(): sent and checked by the same person), maybe days later.
            'paid_on' => $payment?->verified_by && $payment->submitted_by === $payment->verified_by ? $payment->paid_on?->toDateString() : null,
        ];
    }
}
