<?php

namespace Iquesters\Payment\Http\Controllers\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Http\Controllers\MyPaymentsController;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Models\PaymentMethod;
use Iquesters\Payment\Services\OnlinePayments;
use Iquesters\Payment\Services\PaymentService;
use Iquesters\Payment\Services\Receipts;
use Iquesters\Payment\Support\CheckoutLinks;
use Iquesters\Payment\Support\ProofFields;
use Iquesters\Payment\Support\UpiLink;

/**
 * "My payments" for the apps (/api/payment/v1/me/payments): the signed-in person's own
 * orders, for any organisation (event passes, memberships, donations), and paying one
 * by UPI: go on to pay (the order is fixed from then), then send the transaction ID
 * (and a screenshot when the organisation wants one). The same rules as the website's
 * My payments and pay page (MyPaymentsController, PayController). Times are UTC (ISO 8601).
 */
class MyPaymentsApiController extends Controller
{
    public const PER_PAGE = 20;

    public function __construct(private PaymentService $payments, private OnlinePayments $online, private Receipts $receipts) {}

    /** ?status=pending|paid, ?page, ?per_page. Things to pay first, then the newest. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:pending,paid'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $query = $this->mine($request)->with(['organisation:id,name', 'lines:id,order_id,description,quantity,product_type']);
        if (($filters['status'] ?? null) === 'paid') {
            $query->where('status', Order::STATUS_PAID);
        } elseif (($filters['status'] ?? null) === 'pending') {
            $query->whereIn('status', self::OPEN);
        }
        $page = $query
            ->orderByRaw('case when status in (?, ?) then 0 else 1 end', [Order::STATUS_AWAITING_PAYMENT, Order::STATUS_REJECTED])
            ->latest('id')
            ->paginate((int) ($filters['per_page'] ?? self::PER_PAGE), ['*'], 'page', (int) ($filters['page'] ?? 1));

        return ApiResponse::paginated(
            $page->getCollection()->map(fn (Order $o) => $this->card($o))->all(),
            $page->total(), $page->perPage(), $page->currentPage(), 'Payments.'
        );
    }

    /** One order: its items, the payments sent for it, and how to pay it (when it is still to pay). */
    public function show(Request $request, string $uid): JsonResponse
    {
        // Also a cancelled one (e.g. its time to pay ran out), so the page can say why.
        $order = $this->find($request, $uid, cancelled: true);
        if (! $order) {
            return ApiResponse::notFound('Payment not found.');
        }

        return ApiResponse::success($this->detail($order), 'Payment.');
    }

    /** "Continue to payment": the order can't change from now on; then pay by UPI and send the details. */
    public function start(Request $request, string $uid): JsonResponse
    {
        $order = $this->find($request, $uid);
        if (! $order) {
            return ApiResponse::notFound('Payment not found.');
        }
        if (! $order->isPayable()) {
            return $this->refuse($order->notPayableReason());
        }
        app(OrderService::class)->startPayment($order, (int) $request->user()->getAuthIdentifier());

        return ApiResponse::success($this->detail($order->fresh()), $this->online->offeredFor($order) ? 'Now choose how to pay.' : 'Now pay by UPI, then send the details.');
    }

    /**
     * Pay online: the link to the payment page, opened in a browser (it works for an hour,
     * without signing in there). ?return: where to go afterwards, a page of the public site
     * or the app's own link (myapp://…). The order can't change from now on.
     */
    public function checkout(Request $request, string $uid): JsonResponse
    {
        $order = $this->find($request, $uid);
        if (! $order) {
            return ApiResponse::notFound('Payment not found.');
        }
        if (! $this->online->offeredFor($order)) {
            return $this->refuse($order->isPaid() || $order->timeUp() ? $order->notPayableReason() : "This order can't be paid online.");
        }

        return ApiResponse::success(['url' => CheckoutLinks::for($order, $request->input('return'))], 'Open this page to pay.');
    }

    /** The payment's details: utr (transaction ID), proof (screenshot, multipart), paid_on. As the organisation asks. */
    public function proof(Request $request, string $uid): JsonResponse
    {
        $order = $this->find($request, $uid);
        if (! $order) {
            return ApiResponse::notFound('Payment not found.');
        }
        $fields = ProofFields::for((int) $order->organisation_id);
        if ($fields['utr'] === ProofFields::HIDDEN) {
            $request->request->remove('utr');
        }
        $request->validate([
            'utr' => [$fields['utr'] === ProofFields::REQUIRED ? 'required' : 'nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9 -]{6,32}$/'],
            'proof' => [$fields['proof'] === ProofFields::REQUIRED ? 'required' : 'nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:'.(int) ConfProvider::from(Module::PAYMENT)->proof_max_kb],
            'paid_on' => ['nullable', 'date', 'before_or_equal:today'],
        ], ['utr.regex' => 'Enter the transaction ID as shown in your UPI app (letters and numbers).']);

        try {
            $this->payments->submitProof($order, (int) $request->user()->getAuthIdentifier(), (string) $request->input('utr'), $request->file('proof'), $request->input('paid_on'));
        } catch (\DomainException $e) {
            return $this->refuse($e->getMessage(), 'utr');
        }

        return ApiResponse::success($this->detail($order->fresh()), 'Thank you. Your payment details were sent; the organisers will verify them.');
    }

    /** Waiting for the person: to pay, or to pay again after a payment wasn't accepted. */
    private const OPEN = [Order::STATUS_AWAITING_PAYMENT, Order::STATUS_UNDER_REVIEW, Order::STATUS_REJECTED];

    /** The person's own orders (bought by them), cancelled left out. */
    private function mine(Request $request): Builder
    {
        return Order::query()
            ->where('user_id', (int) $request->user()->getAuthIdentifier())
            ->where('status', '!=', Order::STATUS_CANCELLED);
    }

    private function find(Request $request, string $uid, bool $cancelled = false): ?Order
    {
        $query = $cancelled
            ? Order::query()->where('user_id', (int) $request->user()->getAuthIdentifier())
            : $this->mine($request);

        return $query->where('uid', $uid)->with(['organisation', 'lines'])->first();
    }

    private function card(Order $order): array
    {
        $open = in_array($order->status, [Order::STATUS_AWAITING_PAYMENT, Order::STATUS_REJECTED], true);
        // Its time to pay ran out: no longer to pay (it's being cancelled).
        $toPay = $open && ! $order->timeUp();

        return [
            'uid' => $order->uid,
            'reference' => $order->reference,
            // An event's order: the event's name (its items list the passes); else as My payments says it.
            'what' => MyPaymentsController::kindOf($order) === 'event' && $order->notes ? (string) $order->notes : MyPaymentsController::what($order),
            'kind' => MyPaymentsController::kindOf($order),
            'organisation' => $order->organisation?->name,
            'amount' => (float) $order->total,
            'currency' => $order->currency ?: 'INR',
            'amount_label' => self::money((float) $order->total, $order->currency),
            'status' => $order->status,
            'status_label' => match (true) {
                $order->status === Order::STATUS_UNDER_REVIEW => 'Being checked',
                ($open && ! $toPay) || $order->ranOutOfTime() => 'Time ran out',
                $order->status === Order::STATUS_REJECTED => 'Not accepted, pay again',
                $toPay => 'To pay',
                default => $order->statusLabel(),
            },
            'to_pay' => $toPay,
            // Its time to pay (e.g. an event's time to book): after it, it can't be paid and is
            // cancelled. Null: no time limit.
            'pay_by' => $open ? self::utc($order->pay_by) : null,
            'created_at' => self::utc($order->created_at),
            'paid_at' => self::utc($order->paid_at),
        ];
    }

    private function detail(Order $order): array
    {
        $method = $order->isPayable() ? PaymentMethod::upiFor($order->organisation_id) : null;
        $upi = $method && $method->setting('upi_id') ? UpiLink::for($method, $order) : null;
        $fields = ProofFields::for((int) $order->organisation_id);

        return $this->card($order) + [
            'items' => $order->groupedLines()->map(fn (array $l) => [
                'description' => $l['description'],
                'quantity' => $l['quantity'],
                'total' => $l['total'],
                'total_label' => self::money($l['total'], $order->currency),
            ])->values()->all(),
            'payments' => Payment::query()->where('order_id', $order->id)->latest('id')->get()->map(fn (Payment $p) => [
                'uid' => $p->uid,
                'amount_label' => self::money((float) $p->amount, $p->currency),
                'kind_label' => $p->kindLabel(),
                'utr' => $p->utr,
                'status' => $p->status,
                'status_label' => $p->statusLabel(),
                'reason' => $p->status === Payment::STATUS_REJECTED ? $p->reason : null,
                'sent_at' => self::utc($p->created_at),
            ])->all(),
            // Still to pay: whether it may change first (then "Continue to payment" fixes it), and the UPI details.
            'can_pay' => $order->isPayable(),
            // Why not, for the payer (paid, time ran out, cancelled…); null when it can be paid.
            'not_payable_reason' => $order->isPayable() ? null : $order->notPayableReason(),
            'changeable' => $order->isChangeable(),
            // Online (Razorpay), confirmed at once: what they pay, and the fee in it when the payer bears it.
            // POST …/checkout gives the page to open.
            'online' => $this->onlineCard($order),
            'receipt_url' => $this->receipts->link($order),
            'upi' => $upi ? [
                'link' => $upi,
                'upi_id' => UpiLink::normalise($method->setting('upi_id')),
                'payee' => trim((string) $method->setting('payee_name')) ?: $order->organisation?->name,
            ] : null,
            'proof_fields' => ['utr' => $fields['utr'], 'screenshot' => $fields['proof']],
            'proof_instruction' => ProofFields::instruction($fields),
            'refund_policy' => (string) $order->organisation?->getMetaValue('refund_policy') ?: null,
            // The website's pay page (changing the order, or paying there).
            'pay_url' => PublicSite::route('payment.pay', $order->uid),
        ];
    }

    private function onlineCard(Order $order): ?array
    {
        if (! $this->online->offeredFor($order)) {
            return null;
        }
        $charge = $this->online->charge($order);

        return [
            'amount' => $charge['charge'],
            'amount_label' => self::money($charge['charge'], $order->currency),
            'fee' => $charge['payer_fee'],
            'fee_label' => $charge['payer_fee'] > 0 ? self::money($charge['payer_fee'], $order->currency) : null,
        ];
    }

    private function refuse(string $message, ?string $field = null): JsonResponse
    {
        return ApiResponse::validationError($field ? [$field => [$message]] : [], $message);
    }

    private static function money(float $amount, ?string $currency): string
    {
        return ($currency === 'INR' || ! $currency ? '₹' : $currency.' ').(floor($amount) == $amount ? number_format($amount) : number_format($amount, 2));
    }

    private static function utc(?\DateTimeInterface $at): ?string
    {
        return $at ? Carbon::instance($at)->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }
}
