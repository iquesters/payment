<?php

namespace Iquesters\Payment\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Iquesters\Commerce\Support\OrderException;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Payment\Support\DonationOrders;
use Iquesters\Payment\Support\Donations;
use Iquesters\Payment\Support\PaymentForms;
use Iquesters\UserInterface\Support\FormSchemaOptions;

/**
 * Giving to an organisation from an app (Bearer token), the website's /donate/{uid} form,
 * rules and order (Support\DonationOrders):
 *
 *   GET  /api/payment/v1/me/donate/{organisation uid}   the form (a form schema) filled in, or why not
 *   POST /api/payment/v1/me/donate/{organisation uid}   the order; pay it with /me/payments/{order_uid}
 *
 * ?order= / "order": their donation not yet gone on to pay, changed (the same order).
 */
class DonateApiController extends Controller
{
    public function __construct(private DonationOrders $donations) {}

    public function form(Request $request, string $uid): JsonResponse
    {
        $organisation = $this->organisation($uid);
        $product = $organisation ? Donations::product($organisation) : null;
        if (! $product) {
            return ApiResponse::notFound(($organisation?->name ?? 'This organisation').' is not taking donations right now.');
        }
        $user = $request->user();
        $order = $request->query('order') ? DonationOrders::changeable($user, $organisation, (string) $request->query('order')) : null;
        if ($request->query('order') && ! $order) {
            // As give() and the website: never a new donation's form in its place.
            return ApiResponse::validationError([], 'You have gone on to pay, so this donation can no longer be changed.');
        }
        $verified = Donations::verified($user);
        // Master data lists' options filled in (the website's forms get them from user-interface's form API).
        $form = FormSchemaOptions::expand(PaymentForms::donation($organisation, $product));

        return ApiResponse::success([
            'organisation' => ['uid' => $organisation->uid, 'name' => $organisation->name],
            'label' => Donations::label(),
            'may_give' => $verified,
            'reason' => $verified ? null : 'Please verify your email first: donations are recorded against a verified email or phone.',
            'form' => ['fields' => $form['fields'], 'submit_label' => $form['submitButtonLabel'] ?? 'Continue'],
            'values' => DonationOrders::prefill($product, $user, $order, (string) $request->query('amount', '')),
        ], 'Donation form.');
    }

    public function give(Request $request, string $uid): JsonResponse
    {
        $organisation = $this->organisation($uid);
        $product = $organisation ? Donations::product($organisation) : null;
        if (! $product) {
            return ApiResponse::notFound(($organisation?->name ?? 'This organisation').' is not taking donations right now.');
        }
        $user = $request->user();
        if (! Donations::verified($user)) {
            return ApiResponse::validationError([], 'Please verify your email first: donations are recorded against a verified email or phone.');
        }
        $validator = Validator::make($request->all(), DonationOrders::rules($product), DonationOrders::messages($product));
        if ($validator->fails()) {
            return ApiResponse::validationError($validator->errors()->toArray(), $validator->errors()->first());
        }
        $changing = null;
        if ($request->filled('order')) {
            $changing = DonationOrders::changeable($user, $organisation, (string) $request->input('order'));
            if (! $changing) {
                return ApiResponse::validationError([], 'You have gone on to pay, so this donation can no longer be changed.');
            }
        }

        try {
            ['order' => $order, 'message' => $message] = $this->donations->place($organisation, $product, $user, $validator->validated(), $changing);
        } catch (OrderException $e) {
            return ApiResponse::validationError($e->errors ?? [], $e->getMessage());
        }

        return ApiResponse::success(['order_uid' => $order->uid, 'reference' => $order->reference, 'total' => (float) $order->total, 'message' => $message], $message);
    }

    private function organisation(string $uid): ?Organisation
    {
        return Organisation::query()->where('uid', $uid)->where('status', 'active')->first();
    }
}
