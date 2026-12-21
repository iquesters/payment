<?php

namespace Iquesters\Payment\Models;

use Illuminate\Database\Eloquent\Model;

/** Where an organisation's withdrawals are sent: a bank account or a UPI ID (details encrypted). */
class PayoutAccount extends Model
{
    public const KIND_BANK = 'bank';

    public const KIND_UPI = 'upi';

    protected $table = 'payment_payout_accounts';

    protected $fillable = ['organisation_id', 'kind', 'details', 'label', 'paused_until', 'updated_by'];

    protected $hidden = ['details'];

    protected $casts = ['details' => 'encrypted:array', 'paused_until' => 'datetime'];

    public static function for(int $organisationId): ?self
    {
        return self::query()->where('organisation_id', $organisationId)->first();
    }

    /** The same account as saved? */
    public function matches(string $kind, array $details): bool
    {
        $saved = (array) $this->details;
        ksort($saved);
        ksort($details);

        return $this->kind === $kind && $saved === $details;
    }

    /** Is it where a withdrawal was to be sent (its payout)? */
    public function isWhere(array $payout): bool
    {
        return $this->matches((string) ($payout['kind'] ?? ''), array_diff_key($payout, ['kind' => 1, 'label' => 1]));
    }

    /** Changed lately: nothing can be withdrawn until then. */
    public function isPaused(): bool
    {
        return $this->paused_until !== null && $this->paused_until->isFuture();
    }

    /** What may be shown: "Account ••••1234 (HDFC0001234)", "••••ta@okaxis". */
    public static function labelOf(string $kind, array $details): string
    {
        if ($kind === self::KIND_UPI) {
            [$name, $bank] = array_pad(explode('@', (string) ($details['upi_id'] ?? ''), 2), 2, '');

            return '••••'.mb_substr($name, -2).'@'.$bank;
        }

        return 'Account ••••'.mb_substr((string) ($details['account_number'] ?? ''), -4).' ('.($details['ifsc'] ?? '').')';
    }
}
