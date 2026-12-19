<?php

namespace Iquesters\Payment\Tests\Feature;

use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Support\Donations;
use Iquesters\Payment\Tests\TestCase;

/** My payments: the person's own orders (donations, passes, memberships), any organisation. */
class MyPaymentsTest extends TestCase
{
    public function test_people_see_only_their_own_orders(): void
    {
        $alpha = $this->makeOrganisation('Alpha Alumni');
        $beta = $this->makeOrganisation('Beta Club');
        $me = $this->makeUser();
        $orders = app(OrderService::class);

        // A pass (paid), a donation (paid) and a membership (waiting) of mine; someone else's; a cancelled one of mine.
        $pass = $this->makeOrder($alpha, $me, 600);
        $pass->forceFill(['notes' => '4th Alumni Meet', 'ref_type' => 'event_registration'])->save();
        $orders->markPaid($pass, 'Verified', 1);
        $donation = Product::create(['organisation_id' => $alpha->id, 'name' => 'Donation', 'type' => 'donation', 'price' => 1, 'currency' => 'INR', 'custom_amount' => true, 'min_amount' => 1]);
        $gift = $orders->create($alpha, ['user_id' => $me->id, 'name' => 'Me'], [['product' => (int) $donation->id, 'amount' => 1000]], ['source' => Donations::SOURCE, 'ref_type' => Donations::SOURCE]);
        $orders->markPaid($gift, 'Verified', 1);
        $membership = Product::create(['organisation_id' => $beta->id, 'name' => 'Membership 2027', 'type' => 'membership', 'price' => 300, 'currency' => 'INR']);
        $waiting = $orders->create($beta, ['user_id' => $me->id, 'name' => 'Me'], [['product' => (int) $membership->id]]);
        $theirs = $this->makeOrder($alpha, $this->makeUser(), 900);
        $cancelled = $this->makeOrder($beta, $me, 50);
        $orders->cancel($cancelled, 'Changed my mind', $me->id);

        $rows = collect($this->actingAs($me)->getJson('/payment/mine/data')->assertOk()->json('response_schema.data'))->keyBy('uid');
        $this->assertEqualsCanonicalizing([$pass->uid, $gift->uid, $waiting->uid], $rows->keys()->all());
        $this->assertSame(['Donation', 'Donation', '₹1,000.00', 'Paid'], [$rows[$gift->uid]['what'], $rows[$gift->uid]['kind'], $rows[$gift->uid]['amount'], $rows[$gift->uid]['status_label']]);
        $this->assertSame(['Event', 'Alpha Alumni'], [$rows[$pass->uid]['kind'], $rows[$pass->uid]['organisation']]);
        $this->assertStringStartsWith('4th Alumni Meet', $rows[$pass->uid]['what']);
        $this->assertSame(['Membership', 'Waiting for payment'], [$rows[$waiting->uid]['kind'], $rows[$waiting->uid]['status_label']]);

        // Filters: paid / pending, and search.
        $this->assertCount(2, $this->actingAs($me)->getJson('/payment/mine/data?status=paid')->json('response_schema.data'));
        $this->assertCount(1, $this->actingAs($me)->getJson('/payment/mine/data?status=pending')->json('response_schema.data'));
        $this->assertCount(1, $this->actingAs($me)->getJson('/payment/mine/data?search=Beta')->json('response_schema.data'));

        // The record: what it was, a thank-you total for donations, the way to pay or see it.
        $this->actingAs($me)->get('/payment/mine/'.$gift->uid.'/summary')->assertOk()
            ->assertSee('You have given ₹1,000.00 to Alpha Alumni')->assertSee('See the order');
        $this->actingAs($me)->get('/payment/mine/'.$waiting->uid.'/summary')->assertOk()->assertSee('Pay now');

        // Someone else's order: not found.
        $this->actingAs($me)->get('/payment/mine/'.$theirs->uid.'/summary')->assertNotFound();
        $this->actingAs($me)->getJson('/payment/mine/data/'.$theirs->uid)->assertNotFound();
    }

    public function test_with_the_public_pages_off_my_payments_still_lists_my_orders(): void
    {
        ConfProvider::from(Module::PAYMENT)->update(['public_pages' => false]);
        $me = $this->makeUser();
        $order = $this->makeOrder($this->makeOrganisation('Alpha Alumni'), $me, 600);

        // The menu item stays, so its table's rows and record still load.
        $this->actingAs($me)->getJson('/payment/mine/data')->assertOk()->assertJsonFragment(['uid' => $order->uid]);
        $this->getJson('/payment/mine/data/'.$order->uid)->assertOk();
        // The attendee pages themselves are off here.
        $this->get('/pay/'.$order->uid)->assertNotFound();
    }

    public function test_everyone_signed_in_gets_the_menu_item(): void
    {
        $this->seed(\Iquesters\Payment\Database\Seeders\PaymentSeeder::class);

        foreach (['user', 'member', 'admin'] as $role) {
            $this->assertTrue($this->makeUser($role)->can('view-own-payments'), $role);
        }
        $this->assertDatabaseHas('table_schemas', ['slug' => 'payment-mine-table']);
    }
}
