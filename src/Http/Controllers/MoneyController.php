<?php

namespace Iquesters\Payment\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Support\OrganisationAccess;
use Iquesters\Organisation\Support\OrganisationContext;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Models\LedgerEntry;
use Iquesters\Payment\Models\PayoutAccount;
use Iquesters\Payment\Services\Ledger;
use Iquesters\Payment\Services\PayoutAccounts;
use Iquesters\Payment\Services\Withdrawals;
use Iquesters\Payment\Support\Money;
use Iquesters\Payment\Support\PaymentAccess;
use Iquesters\Payment\Support\PaymentForms;
use Iquesters\Payment\Support\PaymentTables;
use Iquesters\Payment\Support\UpiLink;

/**
 * Money: what an organisation collected online, the fees, what it can withdraw
 * now, every movement, where its money is sent and asking for it.
 */
class MoneyController extends Controller
{
    use Loggable;

    public function __construct(private Ledger $ledger, private Withdrawals $withdrawals, private PayoutAccounts $accounts) {}

    /** The organisation worked in, else the first one managed. */
    public function index(Request $request): RedirectResponse
    {
        $ids = PaymentAccess::organisationIds($request->user());
        $context = app()->bound(OrganisationContext::class) ? app(OrganisationContext::class)->current($request->user()) : null;
        $organisation = $context && in_array((int) $context->id, $ids, true)
            ? $context
            : Organisation::query()->whereIn('id', $ids)->orderBy('name')->first();
        abort_unless($organisation, 404, 'Create an organisation first.');

        return redirect()->route('payment.money.show', $organisation->uid);
    }

    public function show(Request $request, string $uid): View
    {
        $organisation = $this->organisation($request, $uid);
        $account = PayoutAccount::for((int) $organisation->id);

        return view('payment::money', [
            'organisation' => $organisation,
            'organisations' => Organisation::query()->whereIn('id', PaymentAccess::organisationIds($request->user()))->orderBy('name')->get(['uid', 'name']),
            'money' => $this->ledger->balance((int) $organisation->id),
            'holdDays' => (int) ConfProvider::from(Module::PAYMENT)->withdrawal_hold_days,
            'account' => $account,
            'payoutFormId' => PaymentForms::PAYOUT,
            // The account number and UPI ID saved are never sent back.
            'payoutFormData' => ['kind' => $account?->kind ?? PayoutAccount::KIND_BANK, 'holder' => ((array) $account?->details)['holder'] ?? null],
            'withdrawFormId' => PaymentForms::WITHDRAW,
            'withdrawalsTable' => PaymentTables::uid(PaymentTables::WITHDRAWALS),
            'table' => PaymentTables::ledger(),
            'dataUrl' => '/payment/money/'.$organisation->uid.'/data',
        ]);
    }

    /** The movements (generic table payment-ledger-table). */
    public function data(Request $request, string $uid): JsonResponse
    {
        $organisation = $this->organisation($request, $uid);
        $query = LedgerEntry::real(LedgerEntry::query())->with('order:id,reference,buyer_name')->where('organisation_id', $organisation->id);
        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $total = (clone $query)->count();
        $rows = $query->latest('id')->skip($offset)->take($length)->get()->map(fn (LedgerEntry $e) => [
            'uid' => $e->uid,
            'date' => LocalTime::show($e->created_at, 'datetime') ?: null,
            'what' => $e->label(),
            'reference' => $e->note,
            'buyer' => $e->order?->buyer_name,
            'amount_label' => ((float) $e->amount > 0 ? '+' : '').Money::format($e->amount, $e->currency),
            'available' => match (true) {
                $e->available_at === null => 'On hold',
                $e->available_at->isFuture() => 'From '.LocalTime::show($e->available_at, 'date'),
                default => 'Yes',
            },
        ])->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $total, 'offset' => $offset, 'length' => $length]]);
    }

    /** Where the money is sent (form payment-payout). */
    public function payout(Request $request, string $uid): JsonResponse
    {
        $organisation = $this->organisation($request, $uid);
        $bank = 'required_if:kind,'.PayoutAccount::KIND_BANK;
        $data = $request->validate([
            'kind' => ['required', Rule::in([PayoutAccount::KIND_BANK, PayoutAccount::KIND_UPI])],
            'holder' => ['required', 'string', 'max:100'],
            'account_number' => ['nullable', $bank, 'string', 'regex:/^[0-9]{6,20}$/'],
            'account_number_again' => ['nullable', $bank, 'string', 'same:account_number'],
            'ifsc' => ['nullable', $bank, 'string', 'regex:/^[A-Za-z]{4}0[A-Za-z0-9]{6}$/'],
            'upi_id' => ['nullable', 'required_if:kind,'.PayoutAccount::KIND_UPI, 'string', 'max:256'],
        ], [
            'account_number.regex' => 'Enter the account number, digits only.',
            'account_number_again.same' => 'The two account numbers differ.',
            'ifsc.regex' => 'An IFSC looks like HDFC0001234.',
            '*.required_if' => 'This is needed.',
        ]);
        $details = $data['kind'] === PayoutAccount::KIND_BANK
            ? ['holder' => trim($data['holder']), 'account_number' => $data['account_number'], 'ifsc' => strtoupper($data['ifsc'])]
            : ['holder' => trim($data['holder']), 'upi_id' => UpiLink::normalise($data['upi_id'])];
        if (isset($details['upi_id']) && ! UpiLink::isValidId($details['upi_id'])) {
            return response()->json(['success' => false, 'message' => 'Check the UPI ID.', 'errors' => ['upi_id' => ['A UPI ID looks like name@bank or mobile@bank.']]], 422);
        }
        $account = $this->accounts->save($organisation, $data['kind'], $details, $request->user());
        if ($account->isPaused()) {
            session()->flash('success', 'Saved. To keep your money safe, withdrawals start again '.LocalTime::show($account->paused_until, 'datetime').'. Every admin gets an email about the change.');
        }

        return response()->json(['success' => true, 'message' => 'Saved.', 'redirect_url' => route('payment.money.show', $organisation->uid)]);
    }

    /** Asking for the money (form payment-withdraw). */
    public function withdraw(Request $request, string $uid): JsonResponse
    {
        $organisation = $this->organisation($request, $uid);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:1', 'max:99999999', 'decimal:0,2'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        try {
            $withdrawal = $this->withdrawals->request($organisation, (float) $data['amount'], (int) $request->user()->id, $data['note'] ?? null);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => ['amount' => [$e->getMessage()]]], 422);
        }
        session()->flash('success', 'Asked for '.Money::format($withdrawal->amount).' ('.$withdrawal->reference.'). You get an email when it is sent.');

        return response()->json(['success' => true, 'message' => 'Asked.', 'redirect_url' => route('payment.money.show', $organisation->uid)]);
    }

    private function organisation(Request $request, string $uid): Organisation
    {
        $organisation = Organisation::query()->where('uid', $uid)->firstOrFail();
        abort_unless(OrganisationAccess::canAdminister($request->user(), $organisation), 404);

        return $organisation;
    }
}
