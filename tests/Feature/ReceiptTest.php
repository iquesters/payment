<?php

namespace Iquesters\Payment\Tests\Feature;

use Illuminate\Support\Carbon;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Payment\Models\PaymentMethod;
use Iquesters\Payment\Models\Receipt;
use Iquesters\Payment\Services\Receipts;
use Iquesters\Payment\Tests\Concerns\UsesRazorpay;
use Iquesters\Payment\Tests\TestCase;

/** The receipt of a paid order, and the tax invoice of an organisation that charges GST. */
class ReceiptTest extends TestCase
{
    use UsesRazorpay;

    private function paid(Order $order): Order
    {
        return app(OrderService::class)->markPaid($order, 'Cash', 1);
    }

    public function test_every_paid_order_gets_a_number_once(): void
    {
        $club = $this->makeOrganisation('Alpha Club');
        $first = $this->makeOrder($club, $this->makeUser());
        $this->assertSame(0, Receipt::query()->count());
        $this->paid($first);
        $this->paid($second = $this->makeOrder($club, $this->makeUser()));

        $year = Receipts::financialYear(now());
        $this->assertSame(["RCT-{$year}-0001", "RCT-{$year}-0002"], Receipt::query()->orderBy('id')->pluck('number')->all());
        // Opened again: the same one.
        $this->assertSame("RCT-{$year}-0001", app(Receipts::class)->for($first->fresh())->number);
        $this->assertSame(2, Receipt::query()->count());

        // Another organisation has its own numbers.
        $this->paid($this->makeOrder($this->makeOrganisation('Beta Club'), $this->makeUser()));
        $this->assertSame(2, Receipt::query()->where('number', "RCT-{$year}-0001")->count());

        // Nothing paid: no receipt.
        $free = $this->makeOrder($club, $this->makeUser(), 0);
        $this->assertTrue($free->isPaid());
        $this->assertNull(app(Receipts::class)->for($free));
    }

    public function test_the_financial_year_starts_in_april(): void
    {
        $this->assertSame('2627', Receipts::financialYear(Carbon::parse('2026-04-01')));
        $this->assertSame('2627', Receipts::financialYear(Carbon::parse('2027-03-31')));
        $this->assertSame('9900', Receipts::financialYear(Carbon::parse('2099-12-01')));
    }

    public function test_it_says_the_day_it_was_paid_not_the_day_it_was_recorded(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 10:00:00', 'UTC'));
        $order = $this->makeOrder($this->makeOrganisation('Alpha Club'), $buyer = $this->makeUser());
        app(\Iquesters\Payment\Services\PaymentService::class)->markPaid($order, 'cash', 600, $this->makeUser()->id, paidOn: '2026-12-20');

        $this->assertSame('2026-12-20', Carbon::parse(app(Receipts::class)->for($order->fresh())->paid_on)->toDateString());
        $this->actingAs($buyer)->get('/payment/receipts/'.$order->uid)->assertOk()->assertSee('20 December 2026')->assertDontSee('24 December 2026');
    }

    public function test_who_may_open_it(): void
    {
        $club = $this->makeOrganisation('Alpha Club');
        $buyer = $this->makeUser();
        $order = $this->paid($this->makeOrder($club, $buyer));
        $url = '/payment/receipts/'.$order->uid;

        $this->get($url)->assertNotFound();
        $this->actingAs($this->makeUser())->get($url)->assertNotFound();
        $this->actingAs($buyer)->get($url)->assertOk()->assertSee('Receipt')->assertSee('Alpha Club')->assertSee($buyer->name)->assertSee('₹600.00')->assertSee($order->reference);
        auth()->logout();
        // Its signed link, for the apps: anyone holding it, for a day.
        $link = app(Receipts::class)->link($order);
        $this->get($link)->assertOk();
        $this->get($link.'x')->assertNotFound();
        $this->travel(2)->days();
        $this->get($link)->assertNotFound();

        // Not paid: none.
        $open = $this->makeOrder($club, $buyer);
        $this->assertNull(app(Receipts::class)->link($open));
        $this->actingAs($buyer)->get('/payment/receipts/'.$open->uid)->assertNotFound();
    }

    public function test_an_organisation_charging_gst_gives_tax_invoices(): void
    {
        $club = $this->makeOrganisation('Alpha Club');
        $this->actingAs($this->memberOf($club, 'admin'));
        $url = '/payment/settings/'.$club->uid;
        $this->putJson($url, ['receipt_gst_rate' => 18])->assertStatus(422)->assertJsonValidationErrors('receipt_gstin');
        $this->putJson($url, ['receipt_gstin' => '19ABCDE', 'receipt_gst_rate' => 18])->assertStatus(422)->assertJsonValidationErrors('receipt_gstin');
        $this->putJson($url, ['receipt_name' => 'Alpha Club Trust', 'receipt_address' => "12 Park Street\nKolkata", 'receipt_gstin' => '19abcde1234f1z5', 'receipt_gst_rate' => 18, 'receipt_sac' => '998596'])->assertOk();

        $buyer = $this->makeUser();
        // ₹1,180 with GST, and a donation (no GST).
        $ticket = $this->makeProduct($club, ['price' => 1180]);
        $gift = $this->makeProduct($club, ['name' => 'Donation', 'type' => 'donation', 'custom_amount' => true, 'price' => 0]);
        $order = app(OrderService::class)->create($club, ['user_id' => $buyer->id, 'name' => $buyer->name], [['product' => $ticket], ['product' => $gift, 'amount' => 500]]);
        $this->paid($order);

        $receipt = Receipt::query()->sole();
        $this->assertSame('INV-'.Receipts::financialYear(now()).'-0001', $receipt->number);
        $this->assertEquals(['rate' => 18, 'taxable' => 1000, 'cgst' => 90, 'sgst' => 90], $receipt->toData()['tax']);
        $this->actingAs($buyer)->get('/payment/receipts/'.$order->uid)->assertOk()
            ->assertSee('Tax invoice')->assertSee('Alpha Club Trust')->assertSee('19ABCDE1234F1Z5')->assertSee('998596')->assertSee('CGST 9%')->assertSee('₹1,680.00');

        // The settings change later: this invoice stays as it was.
        $club->setMetaValue('receipt_name', 'Another name');
        $this->get('/payment/receipts/'.$order->uid)->assertOk()->assertSee('Alpha Club Trust')->assertDontSee('Another name');
    }

    public function test_a_donation_alone_gets_a_receipt_even_with_gst(): void
    {
        $club = $this->makeOrganisation('Alpha Club');
        $club->setMetaValue(Receipts::META_GSTIN, '19ABCDE1234F1Z5');
        $club->setMetaValue(Receipts::META_GST_RATE, '18');
        $buyer = $this->makeUser();
        $gift = $this->makeProduct($club, ['name' => 'Donation', 'type' => 'donation', 'custom_amount' => true, 'price' => 0]);
        $order = app(OrderService::class)->create($club, ['user_id' => $buyer->id, 'name' => $buyer->name], [['product' => $gift, 'amount' => 500]]);
        $this->paid($order);

        $receipt = Receipt::query()->sole();
        $this->assertSame('RCT-'.Receipts::financialYear(now()).'-0001', $receipt->number);
        $this->assertNull($receipt->toData()['tax']);
        $this->actingAs($buyer)->get('/payment/receipts/'.$order->uid)->assertOk()->assertDontSee('Tax invoice')->assertSee('Receipt');
    }

    public function test_paid_online_it_says_how_and_the_fee_the_payer_paid(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation('Alpha Club');
        $this->takesOnline($club, 'payer');
        $buyer = $this->makeUser();
        $order = $this->makeOrder($club, $buyer);
        $row = $this->paidOnline($order);

        $this->actingAs($buyer)->get('/payment/receipts/'.$order->uid)->assertOk()
            ->assertSee('Online')->assertSee($row->gateway_payment_id)->assertSee('Payment fee')->assertSee('₹14.51')->assertSee('₹614.51');
    }

    public function test_the_organisation_opens_its_receipts(): void
    {
        $club = $this->makeOrganisation('Alpha Club');
        $order = $this->paid($this->makeOrder($club, $this->makeUser()));
        $this->actingAs($this->memberOf($club, 'admin'))->get('/payment/receipts/'.$order->uid)->assertOk();
        $this->assertContains($this->actingAs($this->memberOf($this->makeOrganisation('Beta'), 'admin'))->get('/payment/receipts/'.$order->uid)->getStatusCode(), [403, 404]);
    }

    public function test_the_admin_s_payment_record_shows_the_fees(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation('Alpha Club');
        $this->takesOnline($club);
        $order = $this->makeOrder($club, $this->makeUser());
        $row = $this->paidOnline($order);
        $this->actingAs($this->memberOf($club, 'admin'))->get('/payment/payments/'.$row->payment->uid.'/summary')->assertOk()
            ->assertSee('Online payment')->assertSee('14.16')->assertSee('585.84')->assertSee('/payment/receipts/'.$order->uid);
        $this->assertSame('Online', $this->getJson('/payment/payments/data')->assertOk()->json('response_schema.data.0.kind'));
    }
}
