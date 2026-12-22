<?php

namespace Iquesters\Payment\Http\Controllers;

use Iquesters\Foundation\Activity\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Support\OrganisationAccess;
use Iquesters\Payment\Config\PaymentConf;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Gateway\OnlineGateway;
use Iquesters\Payment\Models\GatewayOrder;
use Iquesters\Payment\Services\FeeCalculator;
use Iquesters\Payment\Support\PaymentForms;

/**
 * Super-admins: online payments for the whole site (form schema payment-online):
 * Razorpay on or off, its keys, the fees and the withdrawals' rules. The
 * secrets saved are never shown again.
 */
class OnlineSettingsController extends Controller
{
    use Loggable;

    private const SECRETS = ['razorpay_key_secret', 'razorpay_webhook_secret'];

    public function edit(Request $request, OnlineGateway $gateway): View
    {
        $this->authorise($request);
        $conf = $this->conf();
        $fields = ['razorpay_enabled', 'razorpay_key_id', 'gateway_fee_percent', 'platform_fee_percent', 'fee_gst_percent', 'fee_bearer', 'withdrawal_hold_days', 'payout_pause_hours', 'withdrawal_min'];

        return view('payment::online', [
            'formId' => PaymentForms::ONLINE,
            'formData' => ['uid' => 'online'] + collect($fields)->mapWithKeys(fn ($f) => [$f => $conf->{$f}])->all(),
            'saved' => collect(self::SECRETS)->mapWithKeys(fn ($f) => [$f => (string) $conf->{$f} !== ''])->all(),
            'ready' => $gateway->ready(),
            'test' => $gateway->isTest(),
            'webhookUrl' => route('payment.webhooks.razorpay'),
            // Paid twice, or after the order was cancelled: to give back at Razorpay.
            'refunds' => GatewayOrder::query()->with('order:id,reference,buyer_name')->where('status', GatewayOrder::STATUS_REFUND_DUE)->whereColumn('refunded', '<', 'amount')->latest('id')->limit(50)->get(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorise($request);
        $data = $request->validate([
            'razorpay_enabled' => ['nullable', 'boolean'],
            'razorpay_key_id' => ['nullable', 'string', 'max:100', 'regex:/^rzp_(test|live)_[A-Za-z0-9]+$/'],
            'razorpay_key_secret' => ['nullable', 'string', 'max:200'],
            'razorpay_webhook_secret' => ['nullable', 'string', 'max:200'],
            'gateway_fee_percent' => ['required', 'numeric', 'between:0,20'],
            'platform_fee_percent' => ['required', 'numeric', 'between:0,30'],
            'fee_gst_percent' => ['required', 'numeric', 'between:0,40'],
            'fee_bearer' => ['required', Rule::in(array_keys(FeeCalculator::BEARERS))],
            'withdrawal_hold_days' => ['required', 'integer', 'between:0,60'],
            'payout_pause_hours' => ['nullable', 'integer', 'between:0,336'],
            'withdrawal_min' => ['required', 'numeric', 'between:0,1000000'],
        ], ['razorpay_key_id.regex' => 'A Razorpay key ID starts with rzp_test_ or rzp_live_.']);
        $data['razorpay_enabled'] = (bool) ($data['razorpay_enabled'] ?? false);
        $data['razorpay_key_id'] = trim((string) ($data['razorpay_key_id'] ?? ''));
        $conf = $this->conf();
        foreach (self::SECRETS as $secret) {
            $data[$secret] = trim((string) ($data[$secret] ?? ''));
            if ($data[$secret] === '') {
                // Left empty: the one saved stays.
                unset($data[$secret]);
            }
        }
        if ($data['razorpay_enabled'] && ($missing = $this->missing($conf, $data))) {
            return response()->json(['success' => false, 'message' => 'Razorpay needs its keys before it can be turned on.', 'errors' => $missing], 422);
        }
        // Keys only by their name.
        $secret = array_flip([...self::SECRETS, 'razorpay_key_id']);
        $changed = array_filter($data, fn ($value, $key) => (string) $value !== (string) ($conf->{$key} ?? ''), ARRAY_FILTER_USE_BOTH);
        $details = array_filter(['also_changed' => array_keys(array_intersect_key($changed, $secret))]);
        foreach (array_diff_key($changed, $secret) as $key => $value) {
            $details += ["old.{$key}" => $conf->{$key} ?? null, "new.{$key}" => $value];
        }
        $conf->update($data, (int) $request->user()->id);
        if ($changed) {
            ActivityLog::record('payment.online_settings_changed', ['module_settings', 'payment'], $details);
        }
        static::logInfo('Online payment settings saved', ['razorpay' => $data['razorpay_enabled'] ? 'on' : 'off', 'by' => (int) $request->user()->id]);

        return response()->json(['success' => true, 'message' => $data['razorpay_enabled'] ? 'Saved: Razorpay is on.' : 'Saved: Razorpay is off.']);
    }

    /** @return array<string, array<int, string>> what Razorpay still needs, by field */
    private function missing(PaymentConf $conf, array $data): array
    {
        return array_filter([
            'razorpay_key_id' => $data['razorpay_key_id'] === '' ? ['Enter the key ID.'] : null,
            'razorpay_key_secret' => ! isset($data['razorpay_key_secret']) && (string) $conf->razorpay_key_secret === '' ? ['Enter the key secret.'] : null,
            'razorpay_webhook_secret' => ! isset($data['razorpay_webhook_secret']) && (string) $conf->razorpay_webhook_secret === '' ? ['Enter the webhook secret.'] : null,
        ]);
    }

    private function authorise(Request $request): void
    {
        abort_unless(OrganisationAccess::isPlatformAdmin($request->user()), 403);
    }

    /** @return PaymentConf */
    private function conf()
    {
        return ConfProvider::from(Module::PAYMENT);
    }
}
