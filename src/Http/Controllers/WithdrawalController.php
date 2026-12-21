<?php

namespace Iquesters\Payment\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Support\OrganisationAccess;
use Iquesters\Payment\Models\PayoutAccount;
use Iquesters\Payment\Models\Withdrawal;
use Iquesters\Payment\Services\Withdrawals;
use Iquesters\Payment\Support\Money;
use Iquesters\Payment\Support\PaymentAccess;

/**
 * Withdrawals (generic table payment-withdrawal-table): an organisation's admins
 * see their own and may take one back; super-admins see all, send the money and
 * mark it paid, or refuse it.
 */
class WithdrawalController extends Controller
{
    private const TONES = [
        Withdrawal::STATUS_REQUESTED => 'warning',
        Withdrawal::STATUS_SENDING => 'info',
        Withdrawal::STATUS_PAID => 'success',
        Withdrawal::STATUS_REJECTED => 'danger',
        Withdrawal::STATUS_CANCELLED => 'secondary',
    ];

    public function __construct(private Withdrawals $withdrawals) {}

    public function data(Request $request): JsonResponse
    {
        $query = $this->mine($request)->with('organisation:id,name');
        if (isset(Withdrawal::LABELS[$status = (string) $request->query('status', '')])) {
            $query->where('status', $status);
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('reference', 'like', $like)->orWhere('transfer_reference', 'like', $like)
                ->orWhereHas('organisation', fn ($o) => $o->where('name', 'like', $like)));
        }
        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $total = (clone $query)->count();
        $sorts = [
            'reference' => 'reference', 'amount_label' => 'amount', 'status_label' => 'status', 'asked_at' => 'created_at',
            'organisation' => Organisation::query()->select('name')->whereColumn('organisations.id', 'payment_withdrawals.organisation_id'),
        ];
        $sorted = false;
        foreach (array_filter(explode(',', (string) $request->query('sort', ''))) as $sort) {
            if ($column = $sorts[ltrim($sort, '-')] ?? null) {
                $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc');
                $sorted = true;
            }
        }
        if (! $sorted) {
            // Those waiting first.
            $query->orderByRaw('case when status in (?, ?) then 0 else 1 end', [Withdrawal::STATUS_REQUESTED, Withdrawal::STATUS_SENDING]);
        }
        $rows = $query->latest('id')->skip($offset)->take($length)->get()->map(fn (Withdrawal $w) => $this->row($request, $w))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $total, 'offset' => $offset, 'length' => $length]]);
    }

    public function record(Request $request, string $uid): JsonResponse
    {
        return ApiResponse::success($this->row($request, $this->find($request, $uid)));
    }

    /** Record section: the amount and, for the one sending it, the whole account. */
    public function summary(Request $request, string $uid): View
    {
        $withdrawal = $this->find($request, $uid);

        return view('payment::admin.withdrawal', [
            'withdrawal' => $withdrawal,
            'tone' => self::TONES[$withdrawal->status] ?? 'secondary',
            'payout' => (array) $withdrawal->payout,
            'full' => OrganisationAccess::isPlatformAdmin($request->user()),
            'changedSince' => $withdrawal->isOpen() && PayoutAccount::for((int) $withdrawal->organisation_id)?->isWhere((array) $withdrawal->payout) === false,
            'askedBy' => $withdrawal->requested_by ? UserModel::query()->whereKey($withdrawal->requested_by)->value('name') : null,
        ]);
    }

    /** Super-admins: being sent, sent, or refused (form payment-withdrawal-decision). */
    public function decide(Request $request, string $uid): JsonResponse
    {
        abort_unless(OrganisationAccess::isPlatformAdmin($request->user()), 403);
        $withdrawal = $this->find($request, $uid);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['sending', 'paid', 'reject'])],
            'transfer_reference' => ['nullable', 'required_if:decision,paid', 'string', 'max:64'],
            'transferred_on' => ['nullable', 'date', 'before_or_equal:today'],
            'reason' => ['nullable', 'required_if:decision,reject', 'string', 'max:1000'],
        ], [
            'transfer_reference.required_if' => 'Enter the bank\'s reference, so the organisation can find it.',
            'reason.required_if' => 'Say why.',
        ]);
        $by = (int) $request->user()->id;
        try {
            match ($data['decision']) {
                'sending' => $this->withdrawals->sending($withdrawal, $by),
                'paid' => $this->withdrawals->paid($withdrawal, $by, $data['transfer_reference'], $data['transferred_on'] ?? null),
                default => $this->withdrawals->reject($withdrawal, $by, $data['reason']),
            };
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => match ($data['decision']) {
            'sending' => 'Marked as being sent: they can no longer cancel it. Mark it paid once transferred.',
            'paid' => 'Marked paid.',
            default => 'Refused: the money is back in their balance.',
        }]);
    }

    /** The organisation takes its request back (form payment-withdrawal-cancel). */
    public function cancel(Request $request, string $uid): JsonResponse
    {
        try {
            $this->withdrawals->cancel($this->find($request, $uid), (int) $request->user()->id);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Cancelled: the money is back in your balance.']);
    }

    private function mine(Request $request): Builder
    {
        return Withdrawal::query()->whereIn('organisation_id', PaymentAccess::organisationIds($request->user()));
    }

    private function find(Request $request, string $uid): Withdrawal
    {
        return $this->mine($request)->with('organisation:id,uid,name')->where('uid', $uid)->firstOrFail();
    }

    private function row(Request $request, Withdrawal $withdrawal): array
    {
        $operator = OrganisationAccess::isPlatformAdmin($request->user());

        return [
            'uid' => $withdrawal->uid,
            'reference' => $withdrawal->reference,
            'organisation' => $withdrawal->organisation?->name,
            'amount_label' => Money::format($withdrawal->amount, $withdrawal->currency),
            'to' => ((array) $withdrawal->payout)['label'] ?? null,
            'status' => $withdrawal->status,
            'status_label' => $withdrawal->statusLabel(),
            'transfer_reference' => $withdrawal->transfer_reference,
            'asked_at' => LocalTime::show($withdrawal->created_at, 'datetime') ?: null,
            'can_decide' => $operator && $withdrawal->isOpen() ? '1' : '0',
            'can_cancel' => $withdrawal->canCancel() ? '1' : '0',
        ];
    }
}
