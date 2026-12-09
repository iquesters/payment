<?php

namespace Iquesters\Payment\Support;

use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Payment\Models\Payment;

/**
 * This module's part when someone merges two accounts (foundation AccountLifecycle, run by
 * user-management): payments they sent or checked move to the kept account.
 * Deleting an account keeps payments as they are (the organisations' money records; the
 * person shows as "Deleted user"); one being checked holds the deletion up through its
 * order (commerce).
 */
final class AccountData
{
    public static function register(): void
    {
        if (! class_exists(AccountLifecycle::class)) {
            return;
        }
        AccountLifecycle::mover('payment', function (int $from, int $to) {
            Payment::query()->where('submitted_by', $from)->update(['submitted_by' => $to]);
            Payment::query()->where('verified_by', $from)->update(['verified_by' => $to]);

            return [];
        });
    }
}
