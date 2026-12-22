<?php

namespace Iquesters\Payment\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Payment\Models\Withdrawal;
use Iquesters\Payment\Services\PaymentService;
use Iquesters\Payment\Services\Withdrawals;
use Iquesters\Payment\Tests\TestCase;

/** Who confirmed a payment, sent money or changed where it goes (foundation's activity log). */
class ActivityTest extends TestCase
{
    /** @return array<int, array{0: string, 1: array<string, string>}> action, details (without the device) */
    private function entries(): array
    {
        return Activity::query()->orderBy('id')->get()
            ->map(fn (Activity $a) => [$a->action, array_diff_key($a->metaValues(), array_flip(ActivityLog::DEVICE_KEYS))])->all();
    }

    private function assertNowhere(string ...$words): void
    {
        $rows = json_encode([DB::table('activities')->get(), DB::table('activity_metas')->whereNotIn('meta_key', ActivityLog::DEVICE_KEYS)->get()]);
        foreach ($words as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $rows);
        }
    }

    public function test_payments_confirmed_refused_and_recorded(): void
    {
        $organisation = $this->makeOrganisation();
        $admin = $this->memberOf($organisation, 'admin');
        $buyer = $this->makeUser();
        $service = app(PaymentService::class);
        $first = $this->makeOrder($organisation, $buyer);
        $second = $this->makeOrder($organisation, $buyer);
        Activity::query()->delete();

        $payment = $service->submitProof($first, $buyer->id, '412345678901', null);
        $service->reject($payment, 'Rahul never paid', $admin->id);
        $payment = $service->submitProof($first->fresh(), $buyer->id, '412345678901', null);
        $service->verify($payment, $admin->id);
        $service->markPaid($second, 'cash', 600, $admin->id, null, 'Given by Rahul');

        $mine = array_values(array_filter($this->entries(), fn ($e) => str_starts_with($e[0], 'payment.')));
        $this->assertSame(['payment.payment_sent', 'payment.payment_rejected', 'payment.payment_sent', 'payment.payment_verified', 'payment.payment_recorded'], array_column($mine, 0));
        $this->assertEquals(['order' => $second->reference, 'amount' => '600.00', 'kind' => 'cash'], $mine[4][1]);
        $verified = Activity::query()->where('action', 'payment.payment_verified')->sole();
        $this->assertEquals([$payment->uid, $organisation->id, $admin->id], [$verified->record_uid, $verified->organisation_id, $verified->user_id]);
        $this->assertNowhere('412345678901', 'Rahul');
    }

    public function test_the_settings_say_what_changed_without_the_upi_id(): void
    {
        $organisation = $this->makeOrganisation();
        $this->actingAs($this->memberOf($organisation, 'admin'));
        Activity::query()->delete();
        $values = ['upi_enabled' => true, 'upi_id' => 'ttv.alumni@okaxis', 'payee_name' => 'TTV Alumni', 'cash_enabled' => true];
        $this->putJson('/payment/settings/'.$organisation->uid, $values)->assertOk();
        $this->putJson('/payment/settings/'.$organisation->uid, $values)->assertOk(); // nothing changed
        $this->putJson('/payment/settings/'.$organisation->uid, ['upi_id' => 'someone@okaxis', 'cash_enabled' => false] + $values)->assertOk();

        $entries = $this->entries();
        $this->assertSame(['payment.settings_changed', 'payment.settings_changed'], array_column($entries, 0));
        $this->assertSame('Yes', $entries[0][1]['new.upi_enabled']);
        $this->assertEquals(['old.cash_enabled' => 'Yes', 'new.cash_enabled' => 'No', 'also_changed' => 'upi_id'], $entries[1][1]);
        $this->assertNowhere('okaxis', 'TTV Alumni');
    }

    public function test_where_withdrawals_go_and_who_sent_one(): void
    {
        $organisation = $this->makeOrganisation();
        $admin = $this->memberOf($organisation, 'admin');
        $this->actingAs($admin)->putJson('/payment/money/'.$organisation->uid.'/payout', ['kind' => 'bank', 'holder' => 'Alpha Club', 'account_number' => '123456789012', 'account_number_again' => '123456789012', 'ifsc' => 'HDFC0001234'])->assertOk();
        $withdrawal = Withdrawal::create(['organisation_id' => $organisation->id, 'reference' => 'WD-1', 'amount' => 500, 'currency' => 'INR', 'payout' => ['kind' => 'bank', 'label' => 'HDFC'], 'requested_by' => $admin->id]);
        $super = $this->makeUser('super-admin');
        app(Withdrawals::class)->sending($withdrawal, $super->id);
        app(Withdrawals::class)->paid($withdrawal, $super->id, 'HDFCN5202612110001');

        $mine = array_values(array_filter($this->entries(), fn ($e) => str_starts_with($e[0], 'payment.')));
        $this->assertSame(['payment.payout_account_changed', 'payment.withdrawal_sending', 'payment.withdrawal_paid'], array_column($mine, 0));
        $this->assertEquals(['reference' => 'WD-1', 'amount' => '500.00'], $mine[2][1]);
        $this->assertNowhere('123456789012', 'HDFC0001234', 'HDFCN52', 'Alpha Club');
    }
}
