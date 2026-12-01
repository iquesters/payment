<?php

namespace Iquesters\Payment\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Commerce\Support\OrderException;
use Iquesters\Foundation\Rules\MobileNumber;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Payment\Support\Donations;
use Iquesters\Payment\Support\PaymentForms;
use Iquesters\Payment\Support\PaymentNotifications;

/**
 * /donate/{organisation uid}: anyone signed in with a verified email or phone gives
 * to the organisation (its donation product): an order, then the pay page.
 */
class DonationController extends Controller
{
    use Loggable;

    public function __construct(private OrderService $orders) {}

    public function show(Request $request, string $uid): View
    {
        $organisation = $this->organisation($uid);
        $product = Donations::product($organisation);
        abort_unless($product, 404, $organisation->name.' is not taking donations right now.');
        $user = $request->user();
        // Changing a donation not yet paid (the pay page's "Change donation"): its order, filled in.
        $order = $request->query('order') ? $this->changeable($request, $organisation, (string) $request->query('order')) : null;
        $line = $order?->lines->first();
        $meta = (array) ($line?->meta ?? []);
        [$code, $number] = $this->splitPhone((string) ($order?->buyer_phone ?? $user->phone ?? ''));
        // The amount: the order's, else one from a link (?amount=1000).
        $preset = $order ? Donations::key((float) $order->total) : (string) $request->query('amount', '');
        $suggested = in_array($preset, Donations::choices($product), true);

        return view('payment::donate', [
            'organisation' => $organisation,
            'product' => $product,
            'verified' => Donations::verified($user),
            'verifyUrl' => Route::has('verification.notice') ? route('verification.notice') : null,
            'formId' => PaymentForms::syncDonation($organisation, $product),
            'formData' => array_filter([
                // The order's name when changing it; else their name only when it's a real one (not guessed at sign-up).
                'name' => $order?->buyer_name ?? \Iquesters\Foundation\Support\PersonName::real($user) ?? '',
                'email' => $user->email ?? '',
                'phone_code' => $code,
                'phone' => $number,
                'donation_choice' => $suggested ? $preset : ($order && Donations::choices($product) ? 'other' : null),
                'amount' => $order && ! $suggested ? (float) $order->total : null,
                'gender' => isset($meta['gender']) ? (array_search($meta['gender'], Donations::GENDERS, true) ?: null) : null,
                'address' => $meta['address'] ?? null,
                'order' => $order?->uid,
            ], fn ($v) => $v !== null),
            'changing' => $order,
            'publicUrl' => Route::has('organisations.public') ? route('organisations.public', $organisation->uid) : null,
        ]);
    }

    public function store(Request $request, string $uid): JsonResponse
    {
        $organisation = $this->organisation($uid);
        $product = Donations::product($organisation);
        if (! $product) {
            return response()->json(['success' => false, 'message' => $organisation->name.' is not taking donations right now.'], 422);
        }
        $user = $request->user();
        if (! Donations::verified($user)) {
            return response()->json(['success' => false, 'message' => 'Please verify your email first: donations are recorded against a verified email or phone.'], 422);
        }

        $limits = $product->amountLimits();
        $choices = Donations::choices($product);
        $data = $request->validate([
            'donation_choice' => $choices ? ['required', Rule::in($choices)] : ['nullable'],
            'amount' => [
                ...($choices ? ['exclude_unless:donation_choice,other', 'required'] : ['required']),
                'numeric', 'min:'.$limits['min'], 'max:'.($limits['max'] ?? 10000000),
            ],
            'name' => ['required', 'string', 'max:255'],
            'phone_code' => ['nullable', Rule::in(Phone::codes())],
            'phone' => ['required', 'string', 'max:25', new MobileNumber('phone_code')],
            'gender' => ['nullable', Rule::in(array_keys(Donations::GENDERS))],
            'address' => ['nullable', 'string', 'max:500'],
        ], [
            'donation_choice.required' => 'Choose an amount.',
            'donation_choice.in' => 'Choose one of the amounts or "Other amount".',
            'amount.required' => 'Enter the amount you would like to give.',
            'amount.min' => 'A donation is '.$product->amountLimitsText().'.',
            'amount.max' => 'A donation is '.$product->amountLimitsText().'.',
        ]);
        $amount = Donations::amount($product, $data);
        $phone = Phone::format($data['phone_code'] ?? '+91', $data['phone']) ?? trim(($data['phone_code'] ?? '+91').' '.$data['phone']);
        $item = [
            'product' => (int) $product->id,
            'amount' => $amount,
            'meta' => array_filter([
                'donor' => trim($data['name']),
                'user_id' => (int) $user->getAuthIdentifier(),
                'email' => $user->email,
                'phone' => $phone,
                'gender' => isset($data['gender']) ? Donations::GENDERS[$data['gender']] : null,
                'address' => isset($data['address']) ? trim($data['address']) : null,
            ], fn ($v) => $v !== null && $v !== ''),
        ];

        // Changing their donation before paying: the same order (its number and pay link), the new amount.
        if ($request->filled('order')) {
            $order = $this->changeable($request, $organisation, (string) $request->input('order'));
            try {
                $order = $this->orders->change($order, [$item], ['by' => (int) $user->getAuthIdentifier(), 'note' => 'Donation changed by the donor.']);
            } catch (OrderException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors], 422);
            }
            $order->forceFill(['buyer_name' => trim($data['name']), 'buyer_phone' => $phone])->save();
            PaymentNotifications::donationMade($order, true);
            static::logInfo('Donation changed', ['organisation' => $organisation->uid, 'order' => $order->uid, 'amount' => $amount]);

            return response()->json([
                'success' => true,
                'message' => 'Saved: your donation is now '.$product->formatAmount($amount).'.',
                'redirect_url' => route('payment.pay', $order->uid),
            ]);
        }

        try {
            $order = $this->orders->create($organisation, [
                'user_id' => (int) $user->getAuthIdentifier(),
                'name' => trim($data['name']),
                // The account's email (verified), not one typed in.
                'email' => $user->email,
                'phone' => $phone,
            ], [$item], [
                'source' => Donations::SOURCE,
                'ref_type' => Donations::SOURCE,
                'notes' => 'Donation to '.$organisation->name,
                'by' => (int) $user->getAuthIdentifier(),
            ]);
        } catch (OrderException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors], 422);
        }

        // The amount and the pay link by email (like a registration's "please pay").
        PaymentNotifications::donationMade($order);
        static::logInfo('Donation order made', ['organisation' => $organisation->uid, 'order' => $order->uid, 'amount' => $amount]);

        return response()->json([
            'success' => true,
            'message' => 'Thank you! Now pay '.$product->formatAmount($amount).' by UPI.',
            'redirect_url' => route('payment.pay', $order->uid),
        ]);
    }

    /** The donor's own donation order of this organisation that may still change (not gone on to pay). */
    private function changeable(Request $request, Organisation $organisation, string $orderUid): Order
    {
        $order = Order::query()->with('lines')
            ->where('uid', $orderUid)
            ->where('organisation_id', $organisation->id)
            ->where('source', Donations::SOURCE)
            ->where('user_id', (int) $request->user()->getAuthIdentifier())
            ->firstOrFail();
        abort_unless($order->isChangeable(), 409, 'You have gone on to pay, so this donation can no longer be changed.');

        return $order;
    }

    private function organisation(string $uid): Organisation
    {
        return Organisation::query()->where('uid', $uid)->where('status', 'active')->firstOrFail();
    }

    /** "+91 98000 00001" → ["+91", "98000 00001"]. */
    private function splitPhone(string $phone): array
    {
        $phone = trim($phone);
        $codes = Phone::codes();
        usort($codes, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($codes as $code) {
            if (str_starts_with($phone, $code.' ')) {
                return [$code, trim(substr($phone, strlen($code)))];
            }
        }

        return ['+91', $phone];
    }
}
