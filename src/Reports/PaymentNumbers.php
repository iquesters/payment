<?php

namespace Iquesters\Payment\Reports;

use Illuminate\Support\Carbon;
use Iquesters\Foundation\Reporting\DashboardNumbers;
use Iquesters\Foundation\Reporting\ReportScope;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Services\Ledger;

/** The payment dashboard's numbers: money received, waiting to be checked, and ready to withdraw. */
class PaymentNumbers implements DashboardNumbers
{
    public function module(): string
    {
        return 'payment';
    }

    public function reportKey(): ?string
    {
        return 'payments';
    }

    public function numbers(ReportScope $scope): array
    {
        $month = Carbon::now($scope->timezone)->startOfMonth()->utc();
        $payments = fn () => Payment::query()->whereIn('organisation_id', $scope->organisationIds);
        $ready = collect($scope->organisationIds)->sum(fn (int $id) => app(Ledger::class)->balance($id)['available']);

        return [
            ['label' => 'Received', 'value' => (float) $payments()->where('status', Payment::STATUS_VERIFIED)->where('verified_at', '>=', $month)->sum('amount'), 'type' => 'money', 'note' => 'Confirmed this month'],
            ['label' => 'Received so far', 'value' => (float) $payments()->where('status', Payment::STATUS_VERIFIED)->sum('amount'), 'type' => 'money', 'note' => 'All confirmed payments'],
            ['label' => 'To check', 'value' => $payments()->where('status', Payment::STATUS_SUBMITTED)->count(), 'type' => 'number', 'note' => 'Payments waiting for you'],
            ['label' => 'You can withdraw', 'value' => (float) $ready, 'type' => 'money', 'note' => 'From online payments'],
        ];
    }
}
