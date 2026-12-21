<?php

namespace Iquesters\Payment\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Reporting\ReportScope;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Models\PaymentMethod;

/** The payments people made: one row per payment, with how it was paid and who checked it. */
class PaymentsReport extends Report
{
    private const STATUSES = [
        Payment::STATUS_SUBMITTED => ['To be checked', 'wait'],
        Payment::STATUS_VERIFIED => ['Confirmed', 'good'],
        Payment::STATUS_REJECTED => ['Not accepted', 'bad'],
    ];

    public function key(): string
    {
        return 'payments';
    }

    public function title(): string
    {
        return 'Payments';
    }

    public function group(): string
    {
        return 'Money';
    }

    public function description(): string
    {
        return 'Every payment people made, how they paid, and whether it was confirmed.';
    }

    public function icon(): string
    {
        return 'fas fa-money-bill-wave';
    }

    public function query(ReportScope $scope): Builder
    {
        return DB::table('payments')
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->join('organisations', 'organisations.id', '=', 'payments.organisation_id')
            ->leftJoin('users as checkers', 'checkers.id', '=', 'payments.verified_by')
            ->whereIn('payments.organisation_id', $scope->organisationIds);
    }

    public function dateColumn(): string
    {
        return 'payments.created_at';
    }

    public function dateLabel(): string
    {
        return 'Payment date';
    }

    public function columns(ReportScope $scope): array
    {
        return [
            'date' => ['label' => 'Date', 'type' => 'datetime', 'sql' => 'payments.created_at'],
            'method' => ['label' => 'How', 'type' => 'status', 'sql' => 'payments.kind', 'options' => $this->methods()],
            'reference' => ['label' => 'Order', 'type' => 'text', 'sql' => 'orders.reference', 'search' => true],
            'payer' => ['label' => 'Paid by', 'type' => 'text', 'sql' => 'orders.buyer_name', 'search' => true],
            'email' => ['label' => 'Email', 'type' => 'text', 'sql' => 'orders.buyer_email', 'search' => true, 'default' => false],
            'phone' => ['label' => 'Mobile', 'type' => 'text', 'sql' => 'orders.buyer_phone', 'search' => true, 'default' => false],
            'organisation' => ['label' => 'Organisation', 'type' => 'text', 'sql' => 'organisations.name', 'default' => count($scope->organisationIds) > 1],
            'utr' => ['label' => 'UTR / reference', 'type' => 'text', 'sql' => 'payments.utr', 'search' => true],
            'paid_on' => ['label' => 'Paid on', 'type' => 'date', 'sql' => 'payments.paid_on', 'default' => false],
            'checked_by' => ['label' => 'Checked by', 'type' => 'text', 'sql' => 'checkers.name', 'default' => false],
            'checked_at' => ['label' => 'Checked on', 'type' => 'datetime', 'sql' => 'payments.verified_at', 'default' => false],
            'status' => ['label' => 'Status', 'type' => 'status', 'sql' => 'payments.status', 'options' => self::STATUSES],
            'amount' => ['label' => 'Amount', 'type' => 'money', 'sql' => 'payments.amount'],
        ];
    }

    public function filters(ReportScope $scope): array
    {
        $filters = [
            'status' => ['label' => 'Status', 'all' => 'All statuses', 'sql' => 'payments.status', 'options' => array_map(fn ($s) => $s[0], self::STATUSES)],
            'method' => ['label' => 'How they paid', 'all' => 'All ways', 'sql' => 'payments.kind', 'options' => PaymentMethod::KIND_LABELS],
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
            ['label' => 'To be checked', 'set' => ['status' => Payment::STATUS_SUBMITTED]],
            ['label' => 'Confirmed', 'set' => ['status' => Payment::STATUS_VERIFIED]],
        ];
    }

    public function totals(): array
    {
        return [
            'confirmed' => ['label' => 'Confirmed', 'type' => 'money', 'sql' => "COALESCE(SUM(CASE WHEN payments.status = 'verified' THEN payments.amount ELSE 0 END), 0)"],
            'waiting' => ['label' => 'To be checked', 'type' => 'money', 'sql' => "COALESCE(SUM(CASE WHEN payments.status = 'submitted' THEN payments.amount ELSE 0 END), 0)"],
            'all' => ['label' => 'Not rejected', 'type' => 'money', 'sql' => "COALESCE(SUM(CASE WHEN payments.status <> 'rejected' THEN payments.amount ELSE 0 END), 0)", 'hidden' => true],
            'count' => ['label' => 'Payments', 'type' => 'number', 'sql' => 'COUNT(*)'],
        ];
    }

    public function cards(ReportScope $scope): array
    {
        [$month, , $toCheck, $ready] = (new PaymentNumbers)->numbers($scope);

        return [
            $toCheck + ['icon' => 'far fa-hourglass-half'],
            $month + ['icon' => 'fas fa-indian-rupee-sign'],
            $ready + ['icon' => 'fas fa-building-columns', 'main' => true]
                + (Route::has('payment.money.index') ? ['url' => route('payment.money.index'), 'action' => 'Open Money'] : []),
        ];
    }

    public function charts(): array
    {
        return [
            ['key' => 'time', 'title' => 'Payments over time', 'type' => 'line', 'total' => 'all'],
            ['key' => 'method', 'title' => 'How people paid', 'type' => 'donut', 'total' => 'all', 'by' => 'payments.kind', 'options' => $this->methods()],
        ];
    }

    public function rowId(): ?string
    {
        return 'payments.uid';
    }

    public function detailUrl(string $id): ?string
    {
        return Route::has('payment.payments.summary') ? route('payment.payments.summary', $id, false) : null;
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function methods(): array
    {
        return array_map(fn (string $label) => [$label, 'plain'], PaymentMethod::KIND_LABELS);
    }
}
