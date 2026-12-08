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

    protected function prepareDefault(BaseConf $default_values)
    {
        $default_values->public_pages = true;
        $default_values->require_utr = true;
        $default_values->require_proof_file = true;
        $default_values->proof_max_kb = 5120;
        $default_values->donation_label = 'Donate';
    }

    protected function rules(): array
    {
        return [
            'public_pages' => 'boolean',
            'require_utr' => 'boolean',
            'require_proof_file' => 'boolean',
            'proof_max_kb' => 'integer|between:100,20480',
            'donation_label' => 'string|min:2|max:30',
        ];
    }
}
