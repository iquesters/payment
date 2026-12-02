<?php

namespace Iquesters\Payment\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Support\Donations;

/**
 * "My payments" (generic table payment-mine-table): everything the signed-in
 * person bought or gave, for any organisation: donations, event passes,
 * memberships. Only their own orders; cancelled ones left out.
 */
class MyPaymentsController extends Controller
{
    /** Filter by what it is: ?kind=donation|event|membership|other. */
    public const KINDS = ['donation' => 'Donation', 'event' => 'Event', 'membership' => 'Membership', 'other' => 'Other'];

    public function data(Request $request): JsonResponse
    {
        $query = $this->mine($request)->with(['organisation:id,name', 'lines:id,order_id,description,quantity,product_type']);
        if (in_array($status = (string) $request->query('status', ''), ['paid', 'pending'], true)) {
            $status === 'paid'
                ? $query->where('status', Order::STATUS_PAID)
                : $query->whereIn('status', [Order::STATUS_AWAITING_PAYMENT, Order::STATUS_UNDER_REVIEW, Order::STATUS_REJECTED]);
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('reference', 'like', $like)->orWhere('notes', 'like', $like)
                ->orWhereHas('organisation', fn ($o) => $o->where('name', 'like', $like)));
        }

        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $total = (clone $query)->count();
        // The table's column → what it sorts by; ?sort=status_label,-date sorts by several (Shift-click).
        $sorts = [
            'date' => \Illuminate\Support\Facades\DB::raw('coalesce(orders.paid_at, orders.created_at)'),
            'organisation' => \Iquesters\Organisation\Models\Organisation::query()->select('name')->whereColumn('organisations.id', 'orders.organisation_id'),
            'amount' => 'orders.total',
            'status_label' => 'orders.status',
            'reference' => 'orders.reference',
        ];
        $sorted = false;
        foreach (array_filter(explode(',', (string) $request->query('sort', ''))) as $sort) {
            if ($column = $sorts[ltrim($sort, '-')] ?? null) {
                $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc');
                $sorted = true;
            }
        }
        $sorted ? $query->orderByDesc('orders.id') : $query->latest('orders.id');
        $rows = $query->skip($offset)->take($length)->get()->map(fn (Order $o) => $this->row($o))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $total, 'offset' => $offset, 'length' => $length]]);
    }

    public function record(Request $request, string $uid): JsonResponse
    {
        return ApiResponse::success($this->row($this->find($request, $uid)));
    }

    /** Record section: what it was, its payments, and a way to pay or see it. */
    public function summary(Request $request, string $uid): View
    {
        $order = $this->find($request, $uid)->load(['lines', 'organisation']);
        $year = (int) ($order->paid_at ?? $order->created_at)->format('Y');
        // A donation: what they have given this organisation that year (paid only).
        $given = $order->source === Donations::SOURCE
            ? (float) $this->mine($request)->where('organisation_id', $order->organisation_id)->where('source', Donations::SOURCE)
                ->where('status', Order::STATUS_PAID)->whereYear('paid_at', $year)->sum('total')
            : null;

        return view('payment::mine.summary', [
            'order' => $order,
            'payments' => Payment::query()->where('order_id', $order->id)->latest('id')->get(),
            'given' => $given,
            'year' => $year,
        ]);
    }

    /** The person's own orders (bought by them), cancelled left out. */
    private function mine(Request $request): Builder
    {
        return Order::query()
            ->where('user_id', (int) $request->user()->getAuthIdentifier())
            ->where('status', '!=', Order::STATUS_CANCELLED);
    }

    private function find(Request $request, string $uid): Order
    {
        return $this->mine($request)->where('uid', $uid)->firstOrFail();
    }

    public static function kindOf(Order $order): string
    {
        return match (true) {
            $order->source === Donations::SOURCE || $order->ref_type === Donations::SOURCE => 'donation',
            $order->ref_type === 'event_registration' => 'event',
            $order->relationLoaded('lines') && $order->lines->contains('product_type', 'membership') => 'membership',
            default => 'other',
        };
    }

    /** "Donation", "4th Alumni Meet: 2 × Pass", "Membership 2027". */
    public static function what(Order $order): string
    {
        $kind = self::kindOf($order);
        if ($kind === 'donation') {
            return 'Donation';
        }
        $items = $order->relationLoaded('lines')
            ? $order->lines->groupBy('description')->map(fn ($lines, $d) => ($lines->sum('quantity') > 1 ? $lines->sum('quantity').' × ' : '').$d)->implode(', ')
            : '';
        if ($kind === 'event' && $order->notes) {
            return trim($order->notes.($items !== '' ? ': '.$items : ''));
        }

        return $items !== '' ? $items : ((string) $order->notes ?: 'Order '.$order->reference);
    }

    private function row(Order $order): array
    {
        $money = ($order->currency === 'INR' ? '₹' : $order->currency.' ').number_format((float) $order->total, 2);
        $pending = in_array($order->status, [Order::STATUS_AWAITING_PAYMENT, Order::STATUS_REJECTED], true);

        return [
            'uid' => $order->uid,
            'reference' => $order->reference,
            'date' => (\Iquesters\Foundation\Support\LocalTime::show($order->paid_at ?? $order->created_at, 'date') ?: null),
            'what' => self::what($order),
            'kind' => self::KINDS[self::kindOf($order)],
            'organisation' => $order->organisation?->name,
            'amount' => $money,
            'status' => $order->status,
            'status_label' => $order->status === Order::STATUS_UNDER_REVIEW ? 'Being checked' : ($pending ? 'Waiting for payment' : $order->statusLabel()),
            'pay_url' => route('payment.pay', $order->uid),
        ];
    }
}
