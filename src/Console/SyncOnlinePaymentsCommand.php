<?php

namespace Iquesters\Payment\Console;

use Illuminate\Console\Command;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Payment\Gateway\GatewayException;
use Iquesters\Payment\Gateway\OnlineGateway;
use Iquesters\Payment\Models\GatewayOrder;
use Iquesters\Payment\Services\OnlinePayments;

/**
 * Asks the gateway about online payments started and not finished: a payment
 * we weren't told about (the page was closed and the message was lost) is
 * confirmed. Safe to run any time; scheduled every ten minutes.
 */
class SyncOnlinePaymentsCommand extends Command
{
    use Loggable;

    protected $signature = 'payment:sync-online {--days=3 : How far back to look}';

    protected $description = 'Confirm online payments the gateway took but could not tell us about';

    public function handle(OnlineGateway $gateway, OnlinePayments $payments): int
    {
        if (! $gateway->ready()) {
            $this->info('Online payments are off: nothing to do.');

            return self::SUCCESS;
        }
        $paid = 0;
        $checked = 0;
        $waiting = GatewayOrder::query()
            ->where('status', GatewayOrder::STATUS_CREATED)
            ->where('account', $gateway->account())
            ->where('created_at', '>=', now()->subDays(max(1, (int) $this->option('days'))))
            // Someone may be paying it right now.
            ->where('created_at', '<=', now()->subMinutes(5));
        foreach ($waiting->lazyById(100) as $row) {
            try {
                $checked++;
                $paid += $payments->sync($row)->status === GatewayOrder::STATUS_CREATED ? 0 : 1;
            } catch (GatewayException $e) {
                static::logWarning('Online payments could not be checked', ['reason' => $e->getMessage()]);
                $this->warn($e->getMessage());

                return self::FAILURE;
            }
        }
        $this->info("Checked {$checked}, confirmed {$paid}.");

        return self::SUCCESS;
    }
}
