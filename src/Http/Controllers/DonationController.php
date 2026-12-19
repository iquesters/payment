<?php

namespace Iquesters\Payment\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Support\OrderException;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Payment\Support\DonationOrders;
use Iquesters\Payment\Support\Donations;
use Iquesters\Payment\Support\PaymentForms;

/**
 * /donate/{organisation uid}: anyone signed in with a verified email or phone gives
 * to the organisation (its donation product): an order, then the pay page.
 */
class DonationController extends Controller
{
    public function __construct(private DonationOrders $donations) {}

    public function show(Request $request, string $uid): View
    {
        $organisation = $this->organisation($uid);
        $product = Donations::product($organisation);
        abort_unless($product, 404, $organisation->name.' is not taking donations right now.');
        $user = $request->user();
        // Changing a donation not yet paid (the pay page's "Change donation"): its order, filled in.
        $order = $request->query('order') ? $this->changeable($request, $organisation, (string) $request->query('order')) : null;

        return view('payment::donate', [
            'organisation' => $organisation,
            'product' => $product,
            'verified' => Donations::verified($user),
            'verifyUrl' => Route::has('verification.notice') ? route('verification.notice') : null,
            'formId' => PaymentForms::syncDonation($organisation, $product),
            'formData' => DonationOrders::prefill($product, $user, $order, (string) $request->query('amount', '')),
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

        $data = $request->validate(DonationOrders::rules($product), DonationOrders::messages($product));
        // Changing their donation before paying: the same order (its number and pay link), the new amount.
        $changing = $request->filled('order') ? $this->changeable($request, $organisation, (string) $request->input('order')) : null;

        try {
            ['order' => $order, 'message' => $message] = $this->donations->place($organisation, $product, $user, $data, $changing);
        } catch (OrderException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors], 422);
        }

        return response()->json(['success' => true, 'message' => $message, 'redirect_url' => route('payment.pay', $order->uid)]);
    }

    /** The donor's own donation order of this organisation that may still change (not gone on to pay). */
    private function changeable(Request $request, Organisation $organisation, string $orderUid): Order
    {
        $order = DonationOrders::changeable($request->user(), $organisation, $orderUid);
        // Theirs but gone on to pay: 409 with the reason; not theirs (or no such order): 404.
        $theirs = $order || Order::query()->where('uid', $orderUid)->where('organisation_id', $organisation->id)
            ->where('source', Donations::SOURCE)->where('user_id', (int) $request->user()->getAuthIdentifier())->exists();
        abort_unless($theirs, 404);
        abort_unless($order, 409, 'You have gone on to pay, so this donation can no longer be changed.');

        return $order;
    }

    private function organisation(string $uid): Organisation
    {
        return Organisation::query()->where('uid', $uid)->where('status', 'active')->firstOrFail();
    }
}
