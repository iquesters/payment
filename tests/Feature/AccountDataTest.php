<?php

namespace Iquesters\Payment\Tests\Feature;

use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Tests\TestCase;

/** Payments' part in merging two accounts (foundation AccountLifecycle). */
class AccountDataTest extends TestCase
{
    public function test_merging_moves_the_payments_they_sent_or_checked(): void
    {
        $organisation = $this->makeOrganisation();
        $old = $this->makeUser();
        $keep = $this->makeUser();
        $order = $this->makeOrder($organisation, $old);
        $sent = Payment::create(['organisation_id' => $organisation->id, 'order_id' => $order->id, 'kind' => 'upi', 'amount' => 600, 'currency' => 'INR', 'status' => 'submitted', 'submitted_by' => $old->id]);
        $checked = Payment::create(['organisation_id' => $organisation->id, 'order_id' => $order->id, 'kind' => 'upi', 'amount' => 600, 'currency' => 'INR', 'status' => 'verified', 'verified_by' => $old->id]);

        AccountLifecycle::move($old->id, $keep->id);

        $this->assertSame($keep->id, (int) $sent->fresh()->submitted_by);
        $this->assertSame($keep->id, (int) $checked->fresh()->verified_by);
        $this->assertSame(0, Payment::query()->where('submitted_by', $old->id)->orWhere('verified_by', $old->id)->count());
    }
}
