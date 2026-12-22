<?php

namespace Iquesters\Payment\Services;

use Iquesters\Payment\Support\PaymentActivity;
use Illuminate\Support\Facades\DB;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Models\LedgerEntry;
use Iquesters\Payment\Models\PayoutAccount;
use Iquesters\Payment\Models\Withdrawal;
use Iquesters\Payment\Support\Money;
use Iquesters\Payment\Support\PaymentNotifications;

/**
 * An organisation takes out its online money: it asks, the amount is set aside
 * at once (so it can't be asked twice), and the operator sends it by hand and
 * marks it paid, or refuses it (the money comes back). Before transferring, the
 * operator marks it as being sent, so the organisation can't cancel it while the
 * money is on its way (and withdraw it a second time).
 */
class Withdrawals
{
    use Loggable;

    public function __construct(private OrderService $orders, private Ledger $ledger) {}

    /** @throws \DomainException */
    public function request(Organisation $organisation, float $amount, int $userId, ?string $note = null): Withdrawal
    {
        $amount = round($amount, 2);
        $min = max(1, (float) ConfProvider::from(Module::PAYMENT)->withdrawal_min);
        if ($amount < $min) {
            throw new \DomainException('The smallest withdrawal is '.Money::format($min).'.');
        }

        $withdrawal = DB::transaction(function () use ($organisation, $amount, $userId, $note) {
            // One at a time per organisation: two people asking together can't take the same money.
            Organisation::query()->whereKey($organisation->id)->lockForUpdate()->firstOrFail();
            $account = PayoutAccount::for((int) $organisation->id);
            if (! $account) {
                throw new \DomainException('First say where to send the money (bank account or UPI ID).');
            }
            if ($account->isPaused()) {
                throw new \DomainException('The bank details changed, so to keep your money safe you can withdraw from '.LocalTime::show($account->paused_until, 'datetime').'.');
            }
            $available = $this->ledger->balance((int) $organisation->id)['available'];
            if ($amount > $available) {
                throw new \DomainException($available > 0 ? 'You can withdraw up to '.Money::format($available).' now.' : 'There is nothing to withdraw yet.');
            }
            $withdrawal = Withdrawal::create([
                'organisation_id' => $organisation->id,
                'reference' => $this->orders->nextReference($organisation, 'WD'),
                'amount' => $amount,
                'currency' => 'INR',
                'payout' => ['kind' => $account->kind, 'label' => $account->label] + (array) $account->details,
                'note' => $note,
                'requested_by' => $userId,
            ]);
            $this->ledger->enter('withdrawal:'.$withdrawal->uid, $this->about($withdrawal, $userId) + [
                'type' => LedgerEntry::WITHDRAWAL, 'amount' => -$amount, 'note' => $withdrawal->reference,
            ]);

            return $withdrawal;
        });
        static::logInfo('Withdrawal asked', ['withdrawal' => $withdrawal->uid, 'amount' => (string) $withdrawal->amount, 'by' => $userId]);
        PaymentActivity::withdrawal('asked', $withdrawal, $userId);
        PaymentNotifications::withdrawalAsked($withdrawal);

        return $withdrawal;
    }

    /** The operator is about to transfer it: from now on it can't be cancelled. */
    public function sending(Withdrawal $withdrawal, int $adminId): Withdrawal
    {
        $withdrawal = DB::transaction(function () use ($withdrawal, $adminId) {
            $row = Withdrawal::query()->whereKey($withdrawal->id)->lockForUpdate()->firstOrFail();
            if (! $row->canCancel()) {
                throw new \DomainException('This withdrawal is already '.strtolower($row->statusLabel()).'.');
            }
            $row->update(['status' => Withdrawal::STATUS_SENDING, 'handled_by' => $adminId, 'handled_at' => now()]);

            return $row;
        });
        static::logInfo('Withdrawal being sent', ['withdrawal' => $withdrawal->uid, 'by' => $adminId]);
        PaymentActivity::withdrawal('sending', $withdrawal, $adminId);

        return $withdrawal;
    }

    /** The operator sent it: the bank's reference and date. */
    public function paid(Withdrawal $withdrawal, int $adminId, string $reference, ?string $on = null): Withdrawal
    {
        $withdrawal = $this->close($withdrawal, Withdrawal::STATUS_PAID, $adminId, [
            'transfer_reference' => mb_substr(trim($reference), 0, 64),
            'transferred_on' => $on ?: now()->toDateString(),
        ]);
        PaymentNotifications::withdrawalHandled($withdrawal);

        return $withdrawal;
    }

    /** The operator refuses it: the money is available again. */
    public function reject(Withdrawal $withdrawal, int $adminId, string $reason): Withdrawal
    {
        $withdrawal = $this->close($withdrawal, Withdrawal::STATUS_REJECTED, $adminId, ['reason' => $reason]);
        PaymentNotifications::withdrawalHandled($withdrawal);

        return $withdrawal;
    }

    /** The organisation takes its request back, while nobody has started sending it. */
    public function cancel(Withdrawal $withdrawal, int $userId): Withdrawal
    {
        return $this->close($withdrawal, Withdrawal::STATUS_CANCELLED, $userId);
    }

    private function close(Withdrawal $withdrawal, string $status, int $by, array $values = []): Withdrawal
    {
        $withdrawal = DB::transaction(function () use ($withdrawal, $status, $by, $values) {
            $row = Withdrawal::query()->whereKey($withdrawal->id)->lockForUpdate()->firstOrFail();
            if (! $row->isOpen()) {
                throw new \DomainException('This withdrawal is already '.strtolower($row->statusLabel()).'.');
            }
            if ($status === Withdrawal::STATUS_CANCELLED && ! $row->canCancel()) {
                throw new \DomainException('This withdrawal is being sent now, so it can no longer be cancelled.');
            }
            $row->update($values + ['status' => $status, 'handled_by' => $by, 'handled_at' => now()]);
            if ($status !== Withdrawal::STATUS_PAID) {
                $this->ledger->enter('withdrawal_returned:'.$row->uid, $this->about($row, $by) + [
                    'type' => LedgerEntry::WITHDRAWAL_RETURNED, 'amount' => (float) $row->amount, 'note' => $row->reference,
                ]);
            }

            return $row;
        });
        static::logInfo('Withdrawal '.$status, ['withdrawal' => $withdrawal->uid, 'by' => $by]);
        PaymentActivity::withdrawal($status, $withdrawal, $by);

        return $withdrawal;
    }

    private function about(Withdrawal $withdrawal, int $by): array
    {
        return [
            'organisation_id' => $withdrawal->organisation_id,
            'withdrawal_id' => $withdrawal->id,
            'currency' => $withdrawal->currency ?: 'INR',
            'available_at' => now(),
            'created_by' => $by,
        ];
    }
}
