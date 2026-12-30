<?php

namespace Iquesters\Payment\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Organisation\Support\OrganisationContext;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Models\PaymentMethod;
use Iquesters\Payment\Services\PaymentService;
use Iquesters\Payment\Support\PaymentAccess;
use Iquesters\Payment\Support\PaymentDetails;
use Iquesters\Payment\Support\PaymentForms;
use Iquesters\Payment\Support\ProofFields;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The verification queue (generic table payment-table, rows from data()):
 * payments sent with their proof; Verify / Reject; Record a payment (cash or
 * UPI at the desk). Super-admins and org-admins, for their organisations.
 */
class PaymentAdminController extends Controller
{
    public function __construct(private PaymentService $payments) {}

    private static function ordinal(int $n): string
    {
        $suffix = in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');

        return $n.$suffix;
    }

    public function data(Request $request): JsonResponse
    {
        $query = $this->scoped($request)->with(['order:id,uid,reference,total,currency,status,buyer_name,buyer_phone', 'organisation:id,name']);
        $status = (string) $request->query('status', '');
        if (in_array($status, array_keys(Payment::LABELS), true)) {
            $query->where('status', $status);
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('utr', 'like', $like)
                ->orWhereHas('order', fn ($o) => $o->where('reference', 'like', $like)->orWhere('buyer_name', 'like', $like)->orWhere('buyer_phone', 'like', $like)));
        }

        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $total = (clone $query)->count();
        // The table's column → what it sorts by; ?sort=status_label,-submitted_at sorts by several (Shift-click).
        $order = fn (string $column) => Order::query()->select($column)->whereColumn('orders.id', 'payments.order_id');
        $sorts = [
            'reference' => $order('reference'),
            'buyer' => $order('buyer_name'),
            'expected' => $order('total'),
            'amount_label' => 'payments.amount',
            'utr' => 'payments.utr',
            'kind' => 'payments.kind',
            'status_label' => 'payments.status',
            'organisation' => \Iquesters\Organisation\Models\Organisation::query()->select('name')->whereColumn('organisations.id', 'payments.organisation_id'),
            'submitted_at' => 'payments.created_at',
        ];
        $sorted = false;
        foreach (array_filter(explode(',', (string) $request->query('sort', ''))) as $sort) {
            if ($column = $sorts[ltrim($sort, '-')] ?? null) {
                $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc');
                $sorted = true;
            }
        }
        if (! $sorted) {
            // Payments waiting for a decision first.
            $query->orderByRaw('case when payments.status = ? then 0 else 1 end', [Payment::STATUS_SUBMITTED]);
        }
        $payments = $query->latest('payments.id')->skip($offset)->take($length)->get();
        // Every payment of these orders, read once: which attempt each one is.
        $sent = Payment::query()->whereIn('order_id', $payments->pluck('order_id')->filter()->unique())->get(['id', 'order_id'])->groupBy('order_id');
        $rows = $payments->map(fn (Payment $p) => $this->row($p, ($sent[$p->order_id] ?? collect())->where('id', '<=', $p->id)->count()))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $total, 'offset' => $offset, 'length' => $length]]);
    }

    public function record(Request $request, string $uid): JsonResponse
    {
        $payment = $this->find($request, $uid);

        return ApiResponse::success($this->row($payment) + PaymentDetails::of($payment));
    }

    /** Expected vs paid, UTR, the screenshot, the order: for a list that still names this address (now the component payment.details). */
    public function summary(Request $request, string $uid): View
    {
        $payment = $this->find($request, $uid)->load(['order.lines', 'method', 'gatewayOrder']);

        return view('payment::admin.summary', ['payment' => $payment]);
    }

    public function proof(Request $request, string $uid): StreamedResponse
    {
        $payment = Payment::query()->with('order')->where('uid', $uid)->firstOrFail();
        abort_unless($payment->order && PaymentAccess::canPay($request->user(), $payment->order), 404);
        $disk = Storage::disk(Payment::PROOF_DISK);
        abort_unless($payment->proof_path && $disk->exists($payment->proof_path), 404);

        return $disk->response($payment->proof_path, $payment->proof_name, ['Cache-Control' => 'private, max-age=600']);
    }

    /** The decision form (payment-decision) posts here. */
    public function decide(Request $request, string $uid): JsonResponse
    {
        $payment = $this->find($request, $uid);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['verify', 'reject'])],
            'note' => ['nullable', 'string', 'max:1000', 'required_if:decision,reject'],
        ], ['note.required_if' => 'Say why, so the payer knows what to fix.']);

        try {
            $data['decision'] === 'verify'
                ? $this->payments->verify($payment, (int) $request->user()->id, $data['note'] ?? null)
                : $this->payments->reject($payment, $data['note'], (int) $request->user()->id);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => $data['decision'] === 'verify' ? 'Payment verified; the order is paid.' : 'Payment rejected; the payer can send it again.']);
    }

    /** The "Record a payment" form (payment-mark-paid) posts here: the order by its reference. */
    public function markPaid(Request $request): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:48']] + $this->markPaidRules());
        // References are counted per organisation, so two can have the same one: the organisation chosen at the top decides.
        $orders = Order::query()->with('organisation')->whereIn('organisation_id', $this->organisationIds($request))
            ->where('reference', strtoupper(trim($data['reference'])))->limit(2)->get();
        if ($orders->count() > 1) {
            $message = 'More than one organisation has this reference: choose the organisation at the top first.';

            return response()->json(['success' => false, 'message' => $message, 'errors' => ['reference' => [$message]]], 422);
        }
        $order = $orders->first();
        if (! $order || ! PaymentAccess::canManage($request->user(), $order)) {
            return response()->json(['success' => false, 'message' => 'No order with that reference.', 'errors' => ['reference' => ['No order with that reference in your organisations.']]], 422);
        }

        return $this->savePaid($request, $order, $data);
    }

    /** One order's own form (recordFor()) posts here ({uid} = the order): that order, whatever its reference. */
    public function recordPaid(Request $request, string $uid): JsonResponse
    {
        $order = $this->manageable($request, $uid);
        $data = $request->validate($this->markPaidRules());
        $answer = $this->savePaid($request, $order, $data);
        if (! $answer->isSuccessful()) {
            return $answer;
        }
        // Back to where the page was opened.
        parse_str((string) parse_url(url()->previous(), PHP_URL_QUERY), $query);
        $message = $answer->getData(true)['message'];
        session()->flash('success', $message);

        return response()->json(['success' => true, 'message' => $message, 'redirect_url' => self::localPath($query['return'] ?? null) ?? route('payment.orders.record', $order->uid)], 201);
    }

    private function markPaidRules(): array
    {
        return [
            'kind' => ['required', Rule::in(PaymentMethod::KINDS)],
            'amount' => ['required', 'numeric', 'min:0'],
            'utr' => ['nullable', 'string', 'max:32'],
            'paid_on' => ['nullable', 'date', 'before_or_equal:'.self::today()],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    private function savePaid(Request $request, Order $order, array $data): JsonResponse
    {
        // By UPI: the UTR and the screenshot as the organisation asks payers for them (Payment settings).
        $upi = $data['kind'] === PaymentMethod::KIND_UPI;
        if ($upi) {
            $fields = ProofFields::for((int) $order->organisation_id);
            $request->validate([
                'utr' => [$fields['utr'] === ProofFields::REQUIRED ? 'required' : 'nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9 -]{6,32}$/'],
                'proof' => [$fields['proof'] === ProofFields::REQUIRED ? 'required' : 'nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:'.(int) ConfProvider::from(Module::PAYMENT)->proof_max_kb],
            ], ['utr.regex' => 'Enter the transaction ID as shown in the UPI app (letters and numbers).']);
        }
        if (round((float) $data['amount'], 2) < round((float) $order->total, 2) && empty($data['note'])) {
            return response()->json(['success' => false, 'message' => 'Less than the order total.', 'errors' => ['note' => ['The amount is less than the total ('.$order->total.'): add a note why.']]], 422);
        }

        try {
            $this->payments->markPaid($order, $data['kind'], (float) $data['amount'], (int) $request->user()->id, $upi ? ($data['utr'] ?? null) : null, $data['note'] ?? null, $upi ? $request->file('proof') : null, $data['paid_on'] ?? self::today());
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => ['reference' => [$e->getMessage()]]], 422);
        }

        return response()->json(['success' => true, 'message' => "Payment recorded; {$order->reference} is paid."], 201);
    }

    /** Today where the admin is (after midnight in India it is still yesterday in UTC). */
    private static function today(): string
    {
        return LocalTime::at(now())->toDateString();
    }

    private function manageable(Request $request, string $uid): Order
    {
        $order = Order::query()->with('organisation')->where('uid', $uid)->first();
        abort_unless($order && $order->organisation && PaymentAccess::canManage($request->user(), $order), 404);

        return $order;
    }

    /** "Record a payment" for one order, filled in: the payer paid the organisers directly and sent no details. */
    public function recordFor(Request $request, string $uid): View|RedirectResponse
    {
        $order = $this->manageable($request, $uid);
        $return = self::localPath($request->query('return'));
        // Nothing to record (paid already, or cancelled): back, else the page says so without the form.
        $open = $order->canMoveTo(Order::STATUS_PAID);
        if (! $open && $return) {
            return redirect($return);
        }

        return view('payment::record', [
            'order' => $order,
            'formId' => $open ? PaymentForms::syncMarkPaid($order->organisation) : null,
            'formData' => [
                'reference' => $order->reference,
                'kind' => PaymentMethod::KIND_UPI,
                'amount' => (string) round((float) $order->total, 2),
                'paid_on' => self::today(),
            ],
            'returnUrl' => $return,
        ]);
    }

    /** A path on this site only: no other hosts, nor characters browsers drop or read as "/" (tab, new line, "\"). */
    private static function localPath(mixed $path): ?string
    {
        return is_string($path) && preg_match('#^/(?!/)[^\x00-\x1F\x7F\\\\]*$#D', $path) ? $path : null;
    }

    private function scoped(Request $request): Builder
    {
        return Payment::query()->whereIn('organisation_id', $this->organisationIds($request));
    }

    /** @return int[] the organisations whose payments they manage; only the one chosen at the top, when one is */
    private function organisationIds(Request $request): array
    {
        $allowed = PaymentAccess::organisationIds($request->user());
        $context = app()->bound(OrganisationContext::class) ? app(OrganisationContext::class)->id($request->user()) : null;
        if ($context && in_array($context, $allowed, true)) {
            $allowed = [$context];
        }

        return $allowed;
    }

    private function find(Request $request, string $uid): Payment
    {
        $payment = Payment::query()->with(['order.organisation', 'organisation:id,name'])->where('uid', $uid)->first();
        abort_unless($payment && $payment->order && PaymentAccess::canManage($request->user(), $payment->order), 404);

        return $payment;
    }

    /** @param int|null $attempt the how-many-th payment sent for its order; left out: counted here */
    private function row(Payment $payment, ?int $attempt = null): array
    {
        $order = $payment->order;
        $mismatch = $order && round((float) $payment->amount, 2) !== round((float) $order->total, 2);
        // The how-many-th payment sent for this order (a resend after a rejection is the 2nd).
        $attempt ??= $order ? Payment::query()->where('order_id', $order->id)->where('id', '<=', $payment->id)->count() : 1;

        return [
            'uid' => $payment->uid,
            'reference' => $order?->reference,
            'buyer' => trim(($order?->buyer_name ?? '').($order?->buyer_phone ? ' · '.$order->buyer_phone : '')),
            'expected' => $order ? $order->currency.' '.number_format((float) $order->total, 2) : null,
            'amount_label' => $payment->currency.' '.number_format((float) $payment->amount, 2).($mismatch ? ' (≠ order)' : ''),
            'utr' => $payment->utr,
            'kind' => $payment->kindLabel(),
            'status' => $payment->status,
            'status_label' => $payment->statusLabel(),
            'paid_on' => (\Iquesters\Foundation\Support\LocalTime::date($payment->paid_on) ?: null),
            'organisation' => $payment->organisation?->name,
            'submitted_at' => (\Iquesters\Foundation\Support\LocalTime::show($payment->created_at, 'datetime') ?: null),
            'is_open' => $payment->status === Payment::STATUS_SUBMITTED ? '1' : '0',
            // For the row card: a coloured badge, the reason of a rejection, a later attempt.
            'status_tone' => PaymentDetails::TONES[$payment->status] ?? 'unknown',
            'reason' => $payment->status === Payment::STATUS_REJECTED ? $payment->reason : null,
            'attempt_label' => $attempt > 1 ? self::ordinal($attempt).' attempt' : null,
            'mismatch_label' => $mismatch ? 'The amount differs from the order total' : null,
            'submitted_at_label' => (\Iquesters\Foundation\Support\LocalTime::show($payment->created_at, 'shorttime') ?: null),
        ];
    }
}
