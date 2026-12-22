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
 *
 * Looks at the checkouts used in the last --days (a reused one counts from its
 * last use). One the gateway refuses is logged and skipped, so the others are
 * still checked; several refused in a row means the gateway is down: it stops
 * and the next run tries again. Any refused one makes the run fail at the end.
 */
class SyncOnlinePaymentsCommand extends Command
{
    use Loggable;

    protected $signature = 'payment:sync-online {--days=3 : How far back to look} {--now : Also those used in the last minutes}';

    protected $description = 'Confirm online payments the gateway took but could not tell us about';

    /** Refused this many times in a row: the gateway is down, stop for now. */
    private const DOWN_AFTER = 3;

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
            ->where('updated_at', '>=', now()->subDays(max(1, (int) $this->option('days'))))
            // Someone may be paying it right now.
            ->when(! $this->option('now'), fn ($q) => $q->where('updated_at', '<=', now()->subMinutes(5)));
        $failed = 0;
        $inARow = 0;
        foreach ($waiting->lazyById(100) as $row) {
            try {
                $checked++;
                $paid += $payments->sync($row)->status === GatewayOrder::STATUS_CREATED ? 0 : 1;
                $inARow = 0;
            } catch (GatewayException $e) {
                $failed++;
                $inARow++;
                static::logWarning('An online payment could not be checked', ['gateway_order' => $row->gateway_order_id, 'reason' => $e->getMessage()]);
                $this->warn("{$row->gateway_order_id}: {$e->getMessage()}");
                if ($inARow >= self::DOWN_AFTER) {
                    $this->warn('The gateway refused '.self::DOWN_AFTER.' in a row: stopping until the next run.');

                    break;
                }
            }
        }
        $this->info("Checked {$checked}, confirmed {$paid}".($failed ? ", {$failed} could not be checked" : '').'.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
