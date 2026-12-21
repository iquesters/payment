<?php

namespace Iquesters\Payment\Services;

use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Payment\Models\LedgerEntry;
use Iquesters\Payment\Models\Withdrawal;

/**
 * Every organisation's online money. Entries are only added, so a balance is
 * their sum; each has a key naming what it is about, so it is entered once.
 */
class Ledger
{
    use Loggable;

    /** Enter it once: nothing happens when its key is there already, or the amount is 0. */
    public function enter(string $key, array $values): ?LedgerEntry
    {
        if (round((float) ($values['amount'] ?? 0), 2) === 0.0) {
            return null;
        }
        $entry = LedgerEntry::query()->firstOrCreate(['key' => $key], $values + ['available_at' => now()]);
        if ($entry->wasRecentlyCreated) {
            static::logInfo('Ledger entry', ['organisation' => $entry->organisation_id, 'key' => $key, 'amount' => (string) $entry->amount]);
        }

        return $entry;
    }

    public function has(string $key): bool
    {
        return LedgerEntry::query()->where('key', $key)->exists();
    }

    /**
     * Payments made with the gateway's test keys aren't counted.
     * waiting: asked for, not sent yet; available: can be withdrawn now;
     * upcoming: still within the days money is held.
     *
     * @return array{collected: float, fees: float, refunded: float, withdrawn: float, waiting: float, balance: float, available: float, upcoming: float}
     */
    public function balance(int $organisationId): array
    {
        $entries = fn () => LedgerEntry::real(LedgerEntry::query())->where('organisation_id', $organisationId);
        $sums = $entries()->selectRaw('type, sum(amount) as total')->groupBy('type')->pluck('total', 'type')->map(fn ($v) => (float) $v);
        $withdrawals = Withdrawal::query()->where('organisation_id', $organisationId)
            ->selectRaw('status, sum(amount) as total')->groupBy('status')->pluck('total', 'status');
        $balance = round((float) $sums->sum(), 2);
        // A refund may take more than what is ready: then nothing is.
        $available = round(max(0, min((float) $entries()->where('available_at', '<=', now())->sum('amount'), $balance)), 2);

        return [
            'collected' => round((float) $sums->get(LedgerEntry::COLLECTION, 0), 2),
            'fees' => round(0 - (float) $sums->get(LedgerEntry::GATEWAY_FEE, 0) - (float) $sums->get(LedgerEntry::PLATFORM_FEE, 0), 2),
            'refunded' => round(0 - (float) $sums->get(LedgerEntry::REFUND, 0), 2),
            'withdrawn' => round((float) ($withdrawals[Withdrawal::STATUS_PAID] ?? 0), 2),
            'waiting' => round((float) ($withdrawals[Withdrawal::STATUS_REQUESTED] ?? 0) + (float) ($withdrawals[Withdrawal::STATUS_SENDING] ?? 0), 2),
            'balance' => $balance,
            'available' => $available,
            'upcoming' => round(max(0, $balance - $available), 2),
        ];
    }
}
