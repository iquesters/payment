<?php

namespace Iquesters\Payment\Config;

use Iquesters\Foundation\Support\BaseConf;
use Iquesters\Payment\Enums\Module;

/** Payment settings (app-wide; each organisation's methods are in payment_methods). */
class PaymentConf extends BaseConf
{
    protected ?string $identifier = Module::PAYMENT;

    /** The UPI transaction ID (UTR) is required with a UPI payment proof. */
    /**
     * The attendee pages served here: the pay page (/pay/{uid}), Donate
     * (/donate/{uid}) and my payments. Off: they go to the public site
     * (foundation public_site_url) at the same path; checking payments stays.
     */
    protected bool $public_pages;

    protected bool $require_utr;

    /** A screenshot is required with a UPI payment proof. */
    protected bool $require_proof_file;

    /** Largest proof file (KB). */
    protected int $proof_max_kb;

    /**
     * The word for giving to an organisation: its public page's button and the
     * form's heading ("{word} to {organisation}"), e.g. "Donate", "Contribute".
     */
    protected string $donation_label;

    /*
     * Online payments (Razorpay): the operator's own account collects for every
     * organisation that turns them on; each organisation's money is kept in the
     * ledger and it asks for withdrawals. Super-admins set these at
     * /payment/online. Secrets (names with "secret") are stored encrypted.
     */
    protected bool $razorpay_enabled;

    /** Minutes the payment window stays open; then it closes itself. A new version of the site waits for open ones. */
    protected int $payment_window_minutes;

    /** What someone reads who starts to pay just while a new version goes live (they wait in line). */
    protected string $payment_wait_message;

    protected string $razorpay_key_id;

    protected string $razorpay_key_secret;

    protected string $razorpay_webhook_secret;

    /** The gateway's fee, % of the amount charged (an estimate until it says the real one). */
    protected float $gateway_fee_percent;

    /** The operator's own fee, % of the order. */
    protected float $platform_fee_percent;

    /** GST on both fees, %. */
    protected float $fee_gst_percent;

    /** Who pays the fees unless the organisation's settings say: organiser (taken from its money) or payer (added to what they pay). */
    protected string $fee_bearer;

    /** Days until money collected can be withdrawn: after it was paid and, for an event, after it is over. */
    protected int $withdrawal_hold_days;

    /** Hours withdrawals wait after an organisation's bank details change. */
    protected int $payout_pause_hours;

    /** Smallest withdrawal. */
    protected float $withdrawal_min;

    protected function prepareDefault(BaseConf $default_values)
    {
        $default_values->public_pages = true;
        $default_values->require_utr = true;
        $default_values->require_proof_file = true;
        $default_values->proof_max_kb = 5120;
        $default_values->donation_label = 'Donate';
        $default_values->razorpay_enabled = false;
        $default_values->payment_window_minutes = 30;
        $default_values->payment_wait_message = 'We are updating Payments for a moment.';
        $default_values->razorpay_key_id = '';
        $default_values->razorpay_key_secret = '';
        $default_values->razorpay_webhook_secret = '';
        $default_values->gateway_fee_percent = 2.0;
        $default_values->platform_fee_percent = 0.0;
        $default_values->fee_gst_percent = 18.0;
        $default_values->fee_bearer = 'organiser';
        $default_values->withdrawal_hold_days = 3;
        $default_values->payout_pause_hours = 48;
        $default_values->withdrawal_min = 100.0;
    }

    protected function rules(): array
    {
        return [
            'public_pages' => 'boolean',
            'require_utr' => 'boolean',
            'require_proof_file' => 'boolean',
            'proof_max_kb' => 'integer|between:100,20480',
            'donation_label' => 'string|min:2|max:30',
            'razorpay_enabled' => 'boolean',
            'payment_window_minutes' => 'integer|between:5,120',
            'payment_wait_message' => 'string|min:5|max:200',
            'razorpay_key_id' => 'nullable|string|max:100',
            'razorpay_key_secret' => 'nullable|string|max:200',
            'razorpay_webhook_secret' => 'nullable|string|max:200',
            'gateway_fee_percent' => 'numeric|between:0,20',
            'platform_fee_percent' => 'numeric|between:0,30',
            'fee_gst_percent' => 'numeric|between:0,40',
            'fee_bearer' => 'in:organiser,payer',
            'withdrawal_hold_days' => 'integer|between:0,60',
            'payout_pause_hours' => 'integer|between:0,336',
            'withdrawal_min' => 'numeric|between:0,1000000',
        ];
    }
}
