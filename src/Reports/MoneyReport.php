<?php

namespace Iquesters\Payment\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Reporting\ReportScope;
use Iquesters\Payment\Models\LedgerEntry;
use Iquesters\Payment\Services\Ledger;

/** Online money in and out: payments received, fees, refunds and withdrawals (the ledger). */
class MoneyReport extends Report
{
    public function key(): string
    {
        return 'online-money';
    }

    public function title(): string
    {
        return 'Online money';
    }

    public function group(): string
    {
        return 'Money';
    }

    public function description(): string
    {
        return 'Online payments, their fees, refunds and what was sent to your bank.';
    }

    public function icon(): string
    {
        return 'fas fa-building-columns';
    }

    public function query(ReportScope $scope): Builder
    {
        return LedgerEntry::real(DB::table('payment_ledger'))
            ->join('organisations', 'organisations.id', '=', 'payment_ledger.organisation_id')
            ->leftJoin('orders', 'orders.id', '=', 'payment_ledger.order_id')
            ->whereIn('payment_ledger.organisation_id', $scope->organisationIds);
    }

    public function dateColumn(): string
    {
        return 'payment_ledger.created_at';
    }

    public function columns(ReportScope $scope): array
    {
        return [
            'date' => ['label' => 'Date', 'type' => 'datetime', 'sql' => 'payment_ledger.created_at'],
            'type' => ['label' => 'Type', 'type' => 'status', 'sql' => 'payment_ledger.type', 'options' => $this->types()],
            'reference' => ['label' => 'Order', 'type' => 'text', 'sql' => 'orders.reference', 'search' => true],
            'payer' => ['label' => 'Buyer', 'type' => 'text', 'sql' => 'orders.buyer_name', 'search' => true],
            'note' => ['label' => 'Details', 'type' => 'text', 'sql' => 'payment_ledger.note', 'search' => true],
            'organisation' => ['label' => 'Organisation', 'type' => 'text', 'sql' => 'organisations.name', 'default' => count($scope->organisationIds) > 1],
            'ready' => ['label' => 'Ready on', 'type' => 'datetime', 'sql' => 'payment_ledger.available_at', 'default' => false],
            'amount' => ['label' => 'Amount', 'type' => 'money', 'sql' => 'payment_ledger.amount'],
        ];
    }

    public function filters(ReportScope $scope): array
    {
        $filters = [
            'type' => ['label' => 'Type', 'all' => 'All types', 'sql' => 'payment_ledger.type', 'options' => LedgerEntry::LABELS],
        ];
        if (count($scope->organisationIds) > 1) {
            $filters['organisation'] = ['label' => 'Organisation', 'all' => 'All organisations', 'sql' => 'organisations.uid',
                'options' => DB::table('organisations')->whereIn('id', $scope->organisationIds)->orderBy('name')->pluck('name', 'uid')->all()];
        }

        return $filters;
    }

    public function quickFilters(): array
    {
        return [
            ['label' => 'Payments received', 'set' => ['type' => LedgerEntry::COLLECTION]],
            ['label' => 'Withdrawals', 'set' => ['type' => LedgerEntry::WITHDRAWAL]],
            ['label' => 'Refunds', 'set' => ['type' => LedgerEntry::REFUND]],
        ];
    }

    public function totals(): array
    {
        $sum = fn (string $types) => "COALESCE(SUM(CASE WHEN payment_ledger.type IN ({$types}) THEN payment_ledger.amount ELSE 0 END), 0)";

        return [
            'received' => ['label' => 'Received', 'type' => 'money', 'sql' => $sum("'collection'")],
            'fees' => ['label' => 'Fees', 'type' => 'money', 'sql' => $sum("'gateway_fee', 'platform_fee'")],
            'refunds' => ['label' => 'Refunds', 'type' => 'money', 'sql' => $sum("'refund'")],
            'withdrawn' => ['label' => 'Withdrawn', 'type' => 'money', 'sql' => $sum("'withdrawal', 'withdrawal_returned'")],
            'net' => ['label' => 'Net', 'type' => 'money', 'sql' => 'COALESCE(SUM(payment_ledger.amount), 0)'],
        ];
    }

    public function cards(ReportScope $scope): array
    {
        $balances = collect($scope->organisationIds)->map(fn (int $id) => app(Ledger::class)->balance($id));

        return [
            ['label' => 'Coming', 'value' => $balances->sum('upcoming'), 'type' => 'money', 'note' => 'Not ready to withdraw yet', 'icon' => 'far fa-hourglass-half'],
            ['label' => 'Sent to you', 'value' => $balances->sum('withdrawn'), 'type' => 'money', 'note' => 'All withdrawals paid', 'icon' => 'fas fa-clock-rotate-left'],
            ['label' => 'You can withdraw', 'value' => $balances->sum('available'), 'type' => 'money', 'note' => 'From online payments', 'icon' => 'fas fa-indian-rupee-sign', 'main' => true]
            + (Route::has('payment.money.index') ? ['url' => route('payment.money.index'), 'action' => 'Withdraw'] : []),
        ];
    }

    public function charts(): array
    {
        return [
            ['key' => 'time', 'title' => 'Received over time', 'type' => 'line', 'total' => 'received'],
        ];
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function types(): array
    {
        return array_map(fn (string $label) => [$label, 'plain'], LedgerEntry::LABELS);
    }
}
