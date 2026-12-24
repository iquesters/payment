<?php

namespace Iquesters\Payment\Tests\Feature;

use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Reporting\ReportScope;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Payment\Models\LedgerEntry;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Reports\MoneyReport;
use Iquesters\Payment\Reports\PaymentNumbers;
use Iquesters\Payment\Reports\PaymentsReport;
use Iquesters\Payment\Tests\TestCase;

class ReportsTest extends TestCase
{
    private function payment(Organisation $organisation, float $amount, string $status): void
    {
        Payment::query()->forceCreate(['uid' => Uid::make(), 'organisation_id' => $organisation->id, 'order_id' => $this->makeOrder($organisation)->id, 'kind' => 'upi_manual', 'amount' => $amount, 'status' => $status, 'verified_at' => $status === Payment::STATUS_VERIFIED ? now() : null]);
    }

    private function totals(Report $report, ReportScope $scope): object
    {
        $query = $report->query($scope);
        foreach ($report->totals() as $key => $total) {
            $query->selectRaw("{$total['sql']} as t_{$key}");
        }

        return $query->first();
    }

    private function rows(Report $report, ReportScope $scope)
    {
        $query = $report->query($scope);
        foreach ($report->columns($scope) as $key => $column) {
            $query->selectRaw("{$column['sql']} as col_{$key}");
        }

        return $query->get();
    }

    public function test_the_payments_numbers_and_report(): void
    {
        $mine = $this->makeOrganisation('Mine');
        $this->payment($mine, 600, Payment::STATUS_VERIFIED);
        $this->payment($mine, 40, Payment::STATUS_SUBMITTED);
        $this->payment($mine, 5, Payment::STATUS_REJECTED);
        $this->payment($this->makeOrganisation('Other'), 7777, Payment::STATUS_VERIFIED);
        $scope = new ReportScope([$mine->id]);

        $this->assertEquals([600, 600, 1, 0], array_column((new PaymentNumbers)->numbers($scope), 'value'));
        $keys = collect(app()->tagged(Report::TAG))->map(fn (Report $r) => $r->key());
        $this->assertTrue($keys->contains('payments') && $keys->contains('online-money'));

        $totals = $this->totals(new PaymentsReport, $scope);
        $this->assertEquals([600, 40, 640, 3], [$totals->t_confirmed, $totals->t_waiting, $totals->t_all, $totals->t_count]);
        $this->assertEqualsCanonicalizing(['600.00', '40.00', '5.00'], $this->rows(new PaymentsReport, $scope)->pluck('col_amount')->all());
        $this->assertCount(3, (new PaymentsReport)->cards($scope));
        $this->assertArrayHasKey('method', (new PaymentsReport)->filters($scope));
        foreach ([new PaymentsReport, new MoneyReport] as $r) {
            $this->assertArrayNotHasKey('organisation', $r->filters(new ReportScope([1, 2])), 'chosen at the top of the page');
        }
    }

    public function test_the_online_money_report(): void
    {
        $mine = $this->makeOrganisation('Mine');
        $add = fn (Organisation $o, string $type, float $amount) => LedgerEntry::query()->create(['organisation_id' => $o->id, 'type' => $type, 'amount' => $amount, 'currency' => 'INR', 'key' => uniqid($type), 'available_at' => now()->subDay()]);
        $add($mine, LedgerEntry::COLLECTION, 600);
        $add($mine, LedgerEntry::GATEWAY_FEE, -14.16);
        $add($mine, LedgerEntry::WITHDRAWAL, -100);
        $add($this->makeOrganisation('Other'), LedgerEntry::COLLECTION, 7777);
        $scope = new ReportScope([$mine->id]);

        $totals = $this->totals(new MoneyReport, $scope);
        $this->assertEquals([600, -14.16, 0, -100, 485.84], [$totals->t_received, $totals->t_fees, $totals->t_refunds, $totals->t_withdrawn, $totals->t_net]);
        $this->assertCount(3, $this->rows(new MoneyReport, $scope));
        $this->assertEquals(485.84, (new MoneyReport)->cards($scope)[2]['value']);
        $this->assertEquals(485.84, (new PaymentNumbers)->numbers($scope)[3]['value']);
    }
}
