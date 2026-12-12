<?php

namespace Iquesters\Payment\Services;

use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Payment\Config\PaymentConf;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Models\PaymentMethod;

/**
 * What an online payment costs, and who pays it (payment settings; an
 * organisation may choose for itself):
 *
 * - organiser: the payer pays the order's total; the fees come out of the
 *   organisation's money (₹600 − ₹14.16 = ₹585.84 at 2% + 18% GST);
 * - payer: the fees are added to what the payer pays; the organisation gets
 *   the whole total.
 */
class FeeCalculator
{
    public const ORGANISER = 'organiser';

    public const PAYER = 'payer';

    public const BEARERS = [
        self::ORGANISER => 'The organisation (taken from the money received)',
        self::PAYER => 'The person paying (added to the amount)',
    ];

    /** Who pays the fees of an organisation's payments. */
    public function bearer(int $organisationId): string
    {
        $own = (string) PaymentMethod::onlineFor($organisationId)?->setting('fee_bearer');

        return isset(self::BEARERS[$own]) ? $own : (string) $this->conf()->fee_bearer;
    }

    /** The gateway's fee with GST on an amount charged, by the settings (until it gives its own figure). */
    public function gatewayFee(float $charged): float
    {
        return round($charged * $this->gatewayRate(), 2);
    }

    /** The operator's own fee with GST, on an order's total. */
    public function platformFee(float $total): float
    {
        $conf = $this->conf();

        return round($total * $conf->platform_fee_percent / 100 * (1 + $conf->fee_gst_percent / 100), 2);
    }

    /** @return array{bearer: string, total: float, payer_fee: float, charge: float} what the payer pays */
    public function charge(float $total, string $bearer): array
    {
        $charge = round($total, 2);
        if ($bearer === self::PAYER) {
            // Enough that the total is left once the gateway has taken its share; rounded up to the paisa.
            $charge = ceil(round(($total + $this->platformFee($total)) / (1 - $this->gatewayRate()) * 100, 4)) / 100;
        }

        return ['bearer' => $bearer, 'total' => round($total, 2), 'payer_fee' => round($charge - $total, 2), 'charge' => round($charge, 2)];
    }

    /** 2% and 18% GST on it: 0.0236. */
    private function gatewayRate(): float
    {
        $conf = $this->conf();

        return $conf->gateway_fee_percent / 100 * (1 + $conf->fee_gst_percent / 100);
    }

    /** @return PaymentConf */
    private function conf()
    {
        return ConfProvider::from(Module::PAYMENT);
    }
}
