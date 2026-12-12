<?php

namespace Iquesters\Payment\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Models\PaymentMethod;
use Iquesters\Payment\Services\OnlinePayments;
use Iquesters\Payment\Services\PaymentService;
use Iquesters\Payment\Support\CheckoutLinks;
use Iquesters\Payment\Support\PaymentAccess;
use Iquesters\Payment\Support\PaymentForms;
use Iquesters\Payment\Support\OrderChangeLinks;
use Iquesters\Payment\Support\ProofFields;
use Iquesters\Payment\Support\UpiLink;

/**
 * The pay page of an order (/pay/{order uid}): the amount, the UPI QR with the
 * exact amount and the reference, then the UTR and screenshot. ?return= (a
 * path on this site) is where "Done" goes back to (e.g. the event page).
 */
class PayController extends Controller
{
    public function __construct(private PaymentService $payments, private OnlinePayments $online) {}

    public function show(Request $request, string $uid): View
    {
        $order = $this->order($request, $uid);
        $method = PaymentMethod::upiFor($order->organisation_id);

        return view('payment::pay', [
            'order' => $order->load(['lines', 'organisation']),
            // Not gone on to pay yet: the order is shown to check first ("Continue to payment").
            'reviewing' => $order->isChangeable(),
            'change' => $order->isChangeable() ? OrderChangeLinks::for($order) : null,
            'startFormId' => PaymentForms::START,
            'method' => $method,
            // Paying online (Razorpay), when it is on for the site and the organisation.
            'online' => $this->online->offeredFor($order) ? $this->online->charge($order) + ['url' => CheckoutLinks::for($order, '/pay/'.$order->uid)] : null,
            'receiptUrl' => $order->isPaid() && (float) $order->total > 0 ? route('payment.receipt', $order->uid) : null,
            'upiLink' => $method && $method->setting('upi_id') ? UpiLink::for($method, $order) : null,
            'payments' => Payment::query()->where('order_id', $order->id)->latest('id')->get(),
            // The organisation's payment-details form (its UTR / screenshot choices).
            'formId' => $order->organisation ? PaymentForms::syncProof($order->organisation) : PaymentForms::PROOF,
            'proofInstruction' => ProofFields::instruction(ProofFields::for((int) $order->organisation_id)),
            'refundPolicy' => (string) $order->organisation?->getMetaValue('refund_policy'),
            'returnUrl' => $this->returnUrl($request),
        ]);
    }

    public function store(Request $request, string $uid): JsonResponse
    {
        $order = $this->order($request, $uid);
        $conf = ConfProvider::from(Module::PAYMENT);
        // As the organisation asks (Payment settings): UTR required / optional / not asked; screenshot required / optional.
        $fields = ProofFields::for((int) $order->organisation_id);
        if ($fields['utr'] === ProofFields::HIDDEN) {
            $request->request->remove('utr');
        }
        $request->validate([
            'utr' => [$fields['utr'] === ProofFields::REQUIRED ? 'required' : 'nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9 -]{6,32}$/'],
            'proof' => [$fields['proof'] === ProofFields::REQUIRED ? 'required' : 'nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:'.(int) $conf->proof_max_kb],
            'paid_on' => ['nullable', 'date', 'before_or_equal:today'],
        ], ['utr.regex' => 'Enter the transaction ID as shown in your UPI app (letters and numbers).']);

        try {
            $this->payments->submitProof($order, (int) $request->user()->id, (string) $request->input('utr'), $request->file('proof'), $request->input('paid_on'));
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => ['utr' => [$e->getMessage()]]], 422);
        }

        // Back to the pay page as it was opened (keeping its ?return=).
        $page = url('/pay/'.$order->uid);
        $previous = url()->previous();
        $back = str_starts_with($previous, $page) ? $previous : $page;
        session()->flash('success', 'Thank you. Your payment details were sent; the organisers will verify them.');

        return response()->json(['success' => true, 'message' => 'Payment details sent.', 'redirect_url' => $back]);
    }

    /** "Continue to payment": the order is fixed from now on; then the QR and the details form show. */
    public function start(Request $request, string $uid): JsonResponse
    {
        $order = $this->order($request, $uid);
        if (! $order->isPayable()) {
            return response()->json(['success' => false, 'message' => 'This order is '.strtolower($order->statusLabel()).'.'], 422);
        }
        app(OrderService::class)->startPayment($order, (int) $request->user()->id);

        $page = url('/pay/'.$order->uid);
        $previous = url()->previous();

        return response()->json(['success' => true, 'message' => $this->online->offeredFor($order) ? 'Now choose how to pay.' : 'Now pay by UPI, then send the details.', 'redirect_url' => str_starts_with($previous, $page) ? $previous : $page]);
    }

    private function order(Request $request, string $uid): Order
    {
        $order = Order::query()->with('organisation')->where('uid', $uid)->first();
        abort_unless($order && PaymentAccess::canPay($request->user(), $order), 404);

        return $order;
    }

    /** A path on this site only (no other hosts). */
    private function returnUrl(Request $request): ?string
    {
        $return = (string) $request->query('return', $request->input('return', ''));

        return str_starts_with($return, '/') && ! str_starts_with($return, '//') ? $return : null;
    }
}
