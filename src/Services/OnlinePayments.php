<?php

namespace Iquesters\Payment\Services;

use Iquesters\Payment\Support\PaymentActivity;
use Iquesters\Foundation\Activity\ActivityLog;
use Illuminate\Support\Facades\DB;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Payment\Gateway\GatewayException;
use Iquesters\Payment\Gateway\GatewayPayment;
use Iquesters\Payment\Gateway\GatewayRefund;
use Iquesters\Payment\Gateway\OnlineGateway;
use Iquesters\Payment\Models\GatewayMessage;
use Iquesters\Payment\Models\GatewayOrder;
use Iquesters\Payment\Models\LedgerEntry;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Models\PaymentMethod;
use Iquesters\Payment\Support\PaymentNotifications;

/**
 * Paying an order online, on the operator's own gateway account: start() makes
 * the gateway's order, its payment window takes the money, and settle() marks
 * our order paid (no person checks it) and enters the organisation's money in
 * the ledger. The gateway tells us twice (the browser and the webhook) and
 * sync() asks it; settle() does its work only once.
 */
class OnlinePayments
{
    use Loggable;

    public function __construct(
        private OnlineGateway $gateway,
        private OrderService $orders,
        private FeeCalculator $fees,
        private Ledger $ledger,
        private MoneyHolds $holds,
    ) {}

    /** On for the site and for the organisation, and this order can be paid so now. */
    public function offeredFor(Order $order): bool
    {
        return $this->gateway->ready()
            && ($order->currency ?: 'INR') === 'INR'
            && (float) $order->total >= 1
            && $order->isPayable()
            && PaymentMethod::onlineFor((int) $order->organisation_id) !== null;
    }

    /** @return array{bearer: string, total: float, payer_fee: float, charge: float} what the payer pays */
    public function charge(Order $order): array
    {
        return $this->fees->charge((float) $order->total, $this->fees->bearer((int) $order->organisation_id));
    }

    /**
     * Going on to pay online: the order is fixed, and the gateway's order made (an
     * unused one for the same amount is used again).
     *
     * @throws \DomainException|GatewayException
     */
    public function start(Order $order, ?int $userId = null): GatewayOrder
    {
        if (! $this->offeredFor($order)) {
            throw new \DomainException($order->isPaid() ? 'This order is already paid.' : "This order can't be paid online.");
        }
        $charge = $this->charge($order);
        $gatewayOrder = GatewayOrder::query()
            ->where('order_id', $order->id)
            ->where('status', GatewayOrder::STATUS_CREATED)
            ->where('account', $this->gateway->account())
            ->where('amount', $charge['charge'])
            ->where('order_amount', $charge['total'])
            ->latest('id')->first();
        // The gateway first: when it can't be reached the order stays changeable.
        $gatewayOrderId = $gatewayOrder?->gateway_order_id ?? $this->gateway->createOrder(self::minor($charge['charge']), 'INR', (string) $order->reference, [
            'order' => (string) $order->uid,
            'reference' => (string) $order->reference,
        ]);
        $this->orders->startPayment($order, $userId);
        // Used again: its last use is what the sync looks back from.
        $gatewayOrder?->touch();

        return $gatewayOrder ?? GatewayOrder::create([
            'organisation_id' => $order->organisation_id,
            'order_id' => $order->id,
            'gateway' => $this->gateway->name(),
            'account' => $this->gateway->account(),
            'gateway_order_id' => $gatewayOrderId,
            'order_amount' => $charge['total'],
            'payer_fee' => $charge['payer_fee'],
            'amount' => $charge['charge'],
            'currency' => 'INR',
            'fee_bearer' => $charge['bearer'],
            'created_by' => $userId,
        ]);
    }

    /**
     * The payment window says it is paid: check its signature, then the gateway's own record.
     * When the gateway can't be asked just now it stays as it is (the webhook or sync() finishes it).
     *
     * @throws \DomainException when the answer isn't the gateway's
     */
    public function confirm(GatewayOrder $gatewayOrder, string $paymentId, string $signature): GatewayOrder
    {
        if (! $this->gateway->checkoutSignatureOk($gatewayOrder->gateway_order_id, $paymentId, $signature)) {
            static::logWarning('Online payment with a wrong signature', ['gateway_order' => $gatewayOrder->uid]);
            throw new \DomainException("This payment couldn't be confirmed. If money left your account, please contact the organisers.");
        }
        try {
            return $this->settle($gatewayOrder, $this->gateway->payment($paymentId));
        } catch (GatewayException $e) {
            static::logWarning('Online payment to confirm later', ['gateway_order' => $gatewayOrder->uid, 'reason' => $e->getMessage()]);

            return $gatewayOrder;
        }
    }

    /**
     * Ask the gateway whether it was paid (a payment we weren't told about).
     *
     * @throws GatewayException
     */
    public function sync(GatewayOrder $gatewayOrder): GatewayOrder
    {
        if ($gatewayOrder->status !== GatewayOrder::STATUS_CREATED || $gatewayOrder->account !== $this->gateway->account()) {
            return $gatewayOrder;
        }
        foreach ($this->gateway->paymentsOf($gatewayOrder->gateway_order_id) as $payment) {
            if ($payment->isCaptured() || $payment->isAuthorised()) {
                return $this->settle($gatewayOrder, $payment);
            }
        }

        return $gatewayOrder;
    }

    /**
     * The gateway's payment → our order paid, the payment recorded, the money in the
     * ledger. Safe to call again for the same payment.
     *
     * @throws GatewayException
     */
    public function settle(GatewayOrder $gatewayOrder, GatewayPayment $payment): GatewayOrder
    {
        if ($payment->id === '' || $payment->orderId !== $gatewayOrder->gateway_order_id) {
            static::logWarning('Online payment of another order ignored', ['gateway_order' => $gatewayOrder->uid]);

            return $gatewayOrder;
        }
        if ($payment->isAuthorised()) {
            $payment = $this->gateway->capture($payment->id, self::minor($gatewayOrder->amount), $gatewayOrder->currency);
        }
        if (! $payment->isCaptured()) {
            $this->note($gatewayOrder, (string) $payment->error);

            return $gatewayOrder->fresh();
        }
        if ($payment->amount !== self::minor($gatewayOrder->amount) || $payment->currency !== $gatewayOrder->currency) {
            static::logError('Online payment of a different amount', ['gateway_order' => $gatewayOrder->uid, 'expected' => self::minor($gatewayOrder->amount), 'got' => $payment->amount]);
            $this->note($gatewayOrder, 'The amount paid differs from the amount asked: check it at the gateway.');

            return $gatewayOrder->fresh();
        }

        $recorded = DB::transaction(fn () => $this->record($gatewayOrder, $payment));
        if ($recorded) {
            static::logInfo('Order paid online', ['gateway_order' => $gatewayOrder->uid, 'payment' => $recorded->uid]);
            PaymentActivity::payment('paid_online', $recorded, $gatewayOrder->created_by === null ? null : (int) $gatewayOrder->created_by);
            PaymentNotifications::send('payment.verified', $recorded);
        }

        return $gatewayOrder->fresh();
    }

    /**
     * The gateway gave money back: taken from the organisation's money, once.
     *
     * @throws GatewayException when a payment we don't know can't be asked about (to be told again)
     */
    public function refunded(GatewayRefund $refund): void
    {
        if ($refund->id === '' || $refund->paymentId === '') {
            return;
        }
        $find = fn () => GatewayOrder::query()->where('gateway_payment_id', $refund->paymentId)->first();
        $found = $find();
        if (! $found) {
            // The gateway doesn't keep the order of its messages: this one may come before its payment's.
            // The payment is entered first, then what was given back.
            $payment = $this->gateway->payment($refund->paymentId);
            $row = $payment->orderId === '' ? null : GatewayOrder::query()->where('gateway_order_id', $payment->orderId)->first();
            if (! $row) {
                return; // Another use of the same gateway account: not ours.
            }
            $this->settle($row, $payment->asTaken());
            $found = $find();
            if (! $found) {
                static::logWarning('Refund of a payment that was not taken for its order', ['gateway_order' => $row->uid, 'refund' => $refund->id]);

                return;
            }
        }
        DB::transaction(function () use ($found, $refund) {
            $row = GatewayOrder::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
            $amount = round($refund->amount / 100, 2);
            if ($row->status !== GatewayOrder::STATUS_PAID) {
                // Never the organisation's money (paid twice): nothing to take. Each refund is
                // added once (by its id: a refund told twice, or in parts), up to what was paid.
                $seen = GatewayMessage::query()->firstOrCreate(
                    ['gateway' => $row->gateway, 'event_id' => 'refund:'.$refund->id],
                    ['type' => 'refund', 'handled_at' => now()]
                );
                if ($seen->wasRecentlyCreated) {
                    $row->update(['refunded' => min((float) $row->amount, round((float) $row->refunded + $amount, 2))]);
                }

                return;
            }
            // The organisation gives back what it was given; a fee the payer paid isn't its money.
            $taken = min($amount, round((float) $row->order_amount - (float) $row->refunded, 2));
            $key = 'refund:'.$refund->id;
            if ($taken <= 0 || $this->ledger->has($key)) {
                return;
            }
            $this->ledger->enter($key, $this->about($row) + [
                'type' => LedgerEntry::REFUND, 'amount' => -$taken, 'note' => 'Refund '.$refund->id,
                // Out of the same money: while that is held, the rest isn't touched.
                'available_at' => LedgerEntry::query()->where('key', 'collection:'.$row->gateway_payment_id)->value('available_at'),
            ]);
            $row->update(['refunded' => round((float) $row->refunded + $taken, 2)]);
            static::logInfo('Online payment refunded', ['gateway_order' => $row->uid, 'amount' => $taken]);
            ActivityLog::record('payment.online_refunded', $row, ['amount' => $taken]);
        });
    }

    /** A try that failed: why, for the admins (the order still waits for payment). */
    public function failed(GatewayPayment $payment): void
    {
        $row = GatewayOrder::query()->where('gateway_order_id', $payment->orderId)->first();
        if ($row) {
            $this->note($row, (string) $payment->error);
        }
    }

    /** In paise. */
    public static function minor(string|float $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    /** The order paid, once (in a transaction); null when there was nothing to do. */
    private function record(GatewayOrder $gatewayOrder, GatewayPayment $payment): ?Payment
    {
        // Locked: the browser and the webhook may tell us at the same moment.
        $row = GatewayOrder::query()->whereKey($gatewayOrder->id)->lockForUpdate()->firstOrFail();
        if ($row->status !== GatewayOrder::STATUS_CREATED) {
            if ($row->gateway_payment_id !== $payment->id) {
                static::logWarning('A second online payment for the same order: give it back at the gateway', ['gateway_order' => $row->uid, 'payment' => $payment->id]);
            }

            return null;
        }
        $order = Order::query()->whereKey($row->order_id)->lockForUpdate()->firstOrFail();
        $row->fill([
            'gateway_payment_id' => $payment->id,
            'method' => $payment->method,
            'gateway_fee' => $payment->fee !== null ? round($payment->fee / 100, 2) : $this->fees->gatewayFee((float) $row->amount),
            'platform_fee' => $this->fees->platformFee((float) $row->order_amount),
            'error' => null,
            'paid_at' => now(),
        ]);
        if (! $order->canMoveTo(Order::STATUS_PAID)) {
            // Paid twice, or cancelled meanwhile: not the organisation's money, it goes back to the payer.
            $row->fill(['status' => GatewayOrder::STATUS_REFUND_DUE, 'error' => $order->isPaid() ? 'The order was already paid.' : 'The order was cancelled.'])->save();
            static::logWarning('Online payment to give back', ['gateway_order' => $row->uid, 'order' => $order->reference]);

            return null;
        }
        $recorded = Payment::create([
            'organisation_id' => $row->organisation_id,
            'order_id' => $order->id,
            'payment_method_id' => PaymentMethod::onlineFor((int) $row->organisation_id)?->id,
            'kind' => PaymentMethod::KIND_RAZORPAY,
            'amount' => $row->order_amount,
            'currency' => $row->currency,
            'utr' => $payment->id,
            'paid_on' => now()->toDateString(),
            'status' => Payment::STATUS_VERIFIED,
            'submitted_by' => $row->created_by, // 0: the system
            'verified_at' => now(),
        ]);
        // Proof of a UPI payment sent earlier for the same order is superseded.
        Payment::query()->where('order_id', $order->id)->where('status', Payment::STATUS_SUBMITTED)
            ->update(['status' => Payment::STATUS_REJECTED, 'reason' => 'Paid online', 'verified_at' => now()]);
        $row->fill(['status' => GatewayOrder::STATUS_PAID, 'payment_id' => $recorded->id])->save();
        $this->enter($row, $order);
        $this->orders->markPaid($order, "Paid online ({$payment->id})", $row->created_by);

        return $recorded;
    }

    /** The organisation's money: the order's total in, and the fees out when it bears them. */
    private function enter(GatewayOrder $row, Order $order): void
    {
        $about = $this->about($row) + [
            'note' => $order->reference,
            'available_at' => $this->holds->availableAt($order, now()),
        ];
        $id = $row->gateway_payment_id;
        $this->ledger->enter("collection:{$id}", $about + ['type' => LedgerEntry::COLLECTION, 'amount' => (float) $row->order_amount]);
        if (! $row->payerBearsFees()) {
            $this->ledger->enter("gateway_fee:{$id}", $about + ['type' => LedgerEntry::GATEWAY_FEE, 'amount' => -(float) $row->gateway_fee]);
            $this->ledger->enter("platform_fee:{$id}", $about + ['type' => LedgerEntry::PLATFORM_FEE, 'amount' => -(float) $row->platform_fee]);
        }
    }

    private function about(GatewayOrder $row): array
    {
        return [
            'organisation_id' => $row->organisation_id,
            'order_id' => $row->order_id,
            'payment_id' => $row->payment_id,
            'currency' => $row->currency,
        ];
    }

    private function note(GatewayOrder $row, string $why): void
    {
        if ($row->status === GatewayOrder::STATUS_CREATED && $why !== '') {
            $row->update(['error' => mb_substr($why, 0, 250)]);
        }
    }
}
