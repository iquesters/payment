<?php

namespace Iquesters\Payment\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Models\PayoutAccount;

/**
 * Where an organisation's money is sent. Changing it pauses withdrawals for a
 * while (the setting payout_pause_hours) and tells every admin of the
 * organisation, so one stolen sign-in can't quietly take the money.
 */
class PayoutAccounts
{
    use Loggable;

    /** @param  array<string, string>  $details  validated: holder, and account_number + ifsc or upi_id */
    public function save(Organisation $organisation, string $kind, array $details, Authenticatable $by): PayoutAccount
    {
        [$account, $changed] = DB::transaction(function () use ($organisation, $kind, $details, $by) {
            Organisation::query()->whereKey($organisation->id)->lockForUpdate()->firstOrFail();
            $account = PayoutAccount::for((int) $organisation->id);
            if ($account?->matches($kind, $details)) {
                return [$account, false];
            }
            $values = [
                'kind' => $kind,
                'details' => $details,
                'label' => PayoutAccount::labelOf($kind, $details),
                // The first one pauses nothing: nothing could be sent before.
                'paused_until' => $account ? now()->addHours($this->pauseHours()) : null,
                'updated_by' => (int) $by->getAuthIdentifier(),
            ];
            if ($account) {
                $account->update($values);
            } else {
                $account = PayoutAccount::create(['organisation_id' => $organisation->id] + $values);
            }

            return [$account, true];
        });
        if ($changed) {
            // Who changed it matters; the numbers don't belong in a log.
            static::logInfo('Payout account changed', ['organisation' => $organisation->uid, 'by' => (int) $by->getAuthIdentifier(), 'paused_until' => $account->paused_until?->toIso8601String()]);
            ActivityLog::record('payment.payout_account_changed', $account, ['kind' => $kind, 'paused_until' => $account->paused_until], (int) $organisation->id, (int) $by->getAuthIdentifier());
            Hook::fire('payment.payout_account.changed', $account, ['organisation' => $organisation, 'by' => $by]);
        }

        return $account;
    }

    private function pauseHours(): int
    {
        return max(0, (int) ConfProvider::from(Module::PAYMENT)->payout_pause_hours);
    }
}
