<?php

namespace Iquesters\Payment\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Iquesters\Payment\Services\GatewayWebhooks;

/**
 * Where Razorpay sends its messages (POST /payment/webhooks/razorpay). No
 * sign-in or CSRF: each message is signed with the webhook secret. A problem
 * here answers 500, so Razorpay sends the message again.
 */
class GatewayWebhookController extends Controller
{
    public function razorpay(Request $request, GatewayWebhooks $webhooks): JsonResponse
    {
        $ours = $webhooks->handle(
            (string) $request->getContent(),
            (string) $request->header('X-Razorpay-Signature'),
            (string) $request->header('X-Razorpay-Event-Id'),
        );

        return response()->json(['ok' => $ours], $ours ? 200 : 400);
    }
}
