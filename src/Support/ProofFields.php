<?php

namespace Iquesters\Payment\Support;

use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Models\PaymentMethod;

/**
 * What an organisation asks payers to send after paying by UPI (its Payment
 * settings): the transaction ID (UTR) — required, optional or not asked —
 * and a screenshot — required or optional. Not set: the module settings
 * (require_utr, require_proof_file).
 */
class ProofFields
{
    public const REQUIRED = 'required';

    public const OPTIONAL = 'optional';

    public const HIDDEN = 'hidden';

    public const UTR_CHOICES = [self::REQUIRED => 'Required', self::OPTIONAL => 'Optional', self::HIDDEN => "Don't ask"];

    public const PROOF_CHOICES = [self::REQUIRED => 'Required', self::OPTIONAL => 'Optional'];

    /** @return array{utr: string, proof: string} */
    public static function for(?int $organisationId): array
    {
        $method = $organisationId ? PaymentMethod::upiFor($organisationId) : null;
        $conf = ConfProvider::from(Module::PAYMENT);
        $utr = (string) $method?->setting('utr_field');
        $proof = (string) $method?->setting('proof_field');

        return [
            'utr' => array_key_exists($utr, self::UTR_CHOICES) ? $utr : ((bool) $conf->require_utr ? self::REQUIRED : self::OPTIONAL),
            'proof' => array_key_exists($proof, self::PROOF_CHOICES) ? $proof : ((bool) $conf->require_proof_file ? self::REQUIRED : self::OPTIONAL),
        ];
    }

    /** "After paying, enter the transaction ID (UTR) … and attach a screenshot." as this organisation asks. */
    public static function instruction(array $fields): string
    {
        $parts = array_filter([
            match ($fields['utr']) {
                self::REQUIRED => 'enter the transaction ID (UTR) from your UPI app',
                self::OPTIONAL => 'enter the transaction ID (UTR) from your UPI app if you have it',
                default => null,
            },
            $fields['proof'] === self::REQUIRED ? 'attach a screenshot of the payment' : 'attach a screenshot if you can',
        ]);

        return 'After paying, '.implode(' and ', $parts).'.';
    }
}
