<?php

namespace Iquesters\Payment\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Payment\Models\GatewayOrder;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Models\Withdrawal;

/**
 * This module's part when someone deletes their account or merges two (foundation
 * AccountLifecycle, run by user-management):
 *   - eraser: once the wait is over (user-management's account_deletion_days), the
 *     screenshots of their payments are removed: they often show a name and a UPI ID. The
 *     payments stay (the organisations' money records: amount, date, UTR, status; the
 *     person shows as "Deleted user"). One being checked holds the deletion up through its
 *     order (commerce).
 *   - mover:  payments they sent or checked (and withdrawals) move to the kept account.
 */
final class AccountData
{
    use Loggable;

    public static function register(): void
    {
        if (! class_exists(AccountLifecycle::class)) {
            return;
        }
        AccountLifecycle::eraser('payment', fn (int $userId) => self::erase($userId));
        AccountLifecycle::mover('payment', function (int $from, int $to) {
            Payment::query()->where('submitted_by', $from)->update(['submitted_by' => $to]);
            Payment::query()->where('verified_by', $from)->update(['verified_by' => $to]);
            // Online payments they started; withdrawals they asked for or handled.
            GatewayOrder::query()->where('created_by', $from)->update(['created_by' => $to]);
            Withdrawal::query()->where('requested_by', $from)->update(['requested_by' => $to]);
            Withdrawal::query()->where('handled_by', $from)->update(['handled_by' => $to]);

            return [];
        });
    }

    /**
     * The screenshots they sent, or that were sent for their orders. Not the ones they recorded
     * as an admin for someone else (PaymentService::markPaid(): sent and checked by the same
     * person): those are the buyer's, and go with the buyer's account.
     */
    public static function erase(int $userId): void
    {
        $payments = Payment::query()->whereNotNull('proof_path')
            ->where(fn ($q) => $q
                ->where(fn ($sent) => $sent->where('submitted_by', $userId)
                    ->where(fn ($by) => $by->whereNull('verified_by')->orWhere('verified_by', '!=', $userId)))
                ->orWhereHas('order', fn ($order) => $order->where('user_id', $userId)));
        $files = (clone $payments)->pluck('proof_path', 'id')->all();
        if ($files === []) {
            return;
        }
        Payment::query()->whereIn('id', array_keys($files))
            ->update(['proof_path' => null, 'proof_name' => null, 'proof_mime' => null, 'proof_size' => null]);
        // The files only once the whole erase is saved: undone, the rows would point to nothing.
        DB::afterCommit(fn () => self::removeProofFiles($files));
    }

    /** @param  array<int, string>  $files  payment id => path; one that stays is logged, to remove by hand */
    private static function removeProofFiles(array $files): void
    {
        $disk = Storage::disk(Payment::PROOF_DISK);
        foreach ($files as $paymentId => $path) {
            try {
                $disk->delete($path);
                $left = $disk->exists($path);
            } catch (\Throwable) {
                $left = true;
            }
            if ($left) {
                static::logWarning('A deleted account\'s payment screenshot was not removed: remove it by hand', ['payment' => $paymentId, 'path' => $path]);
            }
        }
    }
}
