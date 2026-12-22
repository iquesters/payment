<?php

namespace Iquesters\Payment\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Foundation\Reporting\ReportScope;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Payment\Gateway\GatewayException;
use Iquesters\Payment\Models\GatewayMessage;
use Iquesters\Payment\Models\GatewayOrder;
use Iquesters\Payment\Models\LedgerEntry;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Models\PaymentMethod;
use Iquesters\Payment\Reports\MoneyReport;
use Iquesters\Payment\Services\Ledger;
use Iquesters\Payment\Services\OnlinePayments;
use Iquesters\Payment\Support\CheckoutLinks;
use Iquesters\Payment\Tests\Concerns\UsesRazorpay;
use Iquesters\Payment\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

/** Paying online (Razorpay): when it is offered, the payment window, the webhook, the fees and the money. */
class OnlinePaymentTest extends TestCase
{
    use UsesRazorpay;

    private function ledger(int $organisationId): array
    {
        return LedgerEntry::query()->where('organisation_id', $organisationId)->orderBy('id')->get()
            ->map(fn ($e) => [$e->type, (float) $e->amount])->all();
    }

    public function test_it_is_offered_only_when_on_for_the_site_and_the_organisation(): void
    {
        $club = $this->makeOrganisation();
        $order = $this->makeOrder($club, $this->makeUser());
        $online = app(OnlinePayments::class);

        // Neither.
        $this->assertFalse($online->offeredFor($order));
        // The organisation only.
        $method = $this->takesOnline($club);
        $this->assertFalse($online->offeredFor($order));
        // Both.
        $this->razorpayOn();
        $this->assertTrue($online->offeredFor($order));
        // The site's switch off, keys and all.
        $this->paymentConf(['razorpay_enabled' => false]);
        $this->assertFalse($online->offeredFor($order));
        // On without its secret.
        $this->paymentConf(['razorpay_enabled' => true, 'razorpay_key_secret' => '']);
        $this->assertFalse($online->offeredFor($order));
        // The organisation's switch off.
        $this->paymentConf(['razorpay_key_secret' => $this->keySecret]);
        $method->update(['is_active' => false]);
        $this->assertFalse($online->offeredFor($order));

        $this->expectException(\DomainException::class);
        $online->start($order);
    }

    public function test_paying_the_order_in_the_window_pays_it_at_once(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $buyer = $this->makeUser();
        $order = $this->makeOrder($club, $buyer, 600);

        $page = $this->get(CheckoutLinks::for($order, '/pay/'.$order->uid))->assertOk()
            ->assertSee('Pay ₹600')->assertSee('checkout.razorpay.com')->assertSee('rzp_live_ABC123')->assertDontSee('Test mode');
        // The secret never reaches the page.
        $page->assertDontSee($this->keySecret);
        $row = GatewayOrder::query()->sole();
        $this->assertSame([GatewayOrder::STATUS_CREATED, '600.00', 'rzp_live_ABC123'], [$row->status, $row->amount, $row->account]);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.razorpay.com/v1/orders' && $r['amount'] === 60000 && $r['receipt'] === 'TTV-MEET-0001' && $r->hasHeader('Authorization'));
        // Going on to pay fixed the order.
        $this->assertFalse($order->fresh()->isChangeable());

        $payment = $this->payAtRazorpay($row);
        $this->postJson('/payment/checkout/'.$row->uid.'/confirm', ['payment_id' => $payment['id'], 'signature' => $this->windowSignature($row, $payment['id'])])
            ->assertOk()->assertJson(['success' => true, 'status' => 'paid']);
        $this->getJson('/payment/checkout/'.$row->uid.'/status')->assertJson(['status' => 'paid']);

        $this->assertTrue($order->fresh()->isPaid());
        $recorded = Payment::query()->sole();
        $this->assertSame([PaymentMethod::KIND_RAZORPAY, Payment::STATUS_VERIFIED, '600.00', $payment['id'], $buyer->id], [$recorded->kind, $recorded->status, $recorded->amount, $recorded->utr, (int) $recorded->submitted_by]);
        // ₹600 less 2% and GST on it: ₹14.16.
        $this->assertSame([['collection', 600.0], ['gateway_fee', -14.16]], $this->ledger($club->id));
        $this->assertSame(585.84, app(Ledger::class)->balance($club->id)['balance']);

        // The page again: paid, nothing to pay.
        $this->get(CheckoutLinks::for($order))->assertOk()->assertSee('This order is paid')->assertDontSee('checkout.razorpay.com');
    }

    public function test_the_same_attempt_is_used_again(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $order = $this->makeOrder($club, $this->makeUser());
        $first = app(OnlinePayments::class)->start($order);
        $again = app(OnlinePayments::class)->start($order->fresh());
        $this->assertSame([$first->id, 1], [$again->id, $this->razorpayOrders]);
    }

    public function test_razorpay_s_own_fee_is_used_when_it_says_one(): void
    {
        $this->razorpayOn(['platform_fee_percent' => 1]);
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $row = $this->paidOnline($this->makeOrder($club, $this->makeUser(), 1000), ['fee' => 1180]);
        $this->assertSame(['11.80', '11.80'], [$row->gateway_fee, $row->platform_fee]);
        // Ours: 1% and 18% GST.
        $this->assertSame([['collection', 1000.0], ['gateway_fee', -11.8], ['platform_fee', -11.8]], $this->ledger($club->id));
    }

    public function test_the_payer_can_bear_the_fee_and_the_organisation_gets_it_all(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club, 'payer');
        $order = $this->makeOrder($club, $this->makeUser(), 600);
        $row = $this->paidOnline($order);
        // ₹614.51 charged: Razorpay takes ₹14.50, ₹600.01 is left.
        $this->assertSame(['600.00', '14.51', '614.51'], [$row->order_amount, $row->payer_fee, $row->amount]);
        $this->assertGreaterThanOrEqual(600.0, round(614.51 - 614.51 * 0.0236, 2));
        $this->assertSame([['collection', 600.0]], $this->ledger($club->id));
        // The order's payment is the order's amount, not the fee's.
        $this->assertSame('600.00', Payment::query()->sole()->amount);
    }

    public function test_the_window_and_the_webhook_pay_it_once(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $row = $this->paidOnline($this->makeOrder($club, $this->makeUser()));
        $payment = reset($this->razorpayPayments);

        $this->webhook('payment.captured', ['payment' => $payment], 'evt_1')->assertOk();
        $this->webhook('order.paid', ['payment' => $payment, 'order' => ['id' => $row->gateway_order_id]], 'evt_2')->assertOk();
        // Sent again.
        $this->webhook('payment.captured', ['payment' => $payment], 'evt_1')->assertOk();

        $this->assertSame(1, Payment::query()->count());
        $this->assertCount(2, $this->ledger($club->id));
        $this->assertSame(2, GatewayMessage::query()->count());
    }

    public function test_the_webhook_alone_pays_it(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $order = $this->makeOrder($club, $this->makeUser());
        $row = app(OnlinePayments::class)->start($order);

        $this->webhook('payment.captured', ['payment' => $this->payAtRazorpay($row)])->assertOk();
        $this->assertTrue($order->fresh()->isPaid());
    }

    public function test_a_message_not_from_razorpay_is_refused(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $order = $this->makeOrder($club, $this->makeUser());
        $payment = $this->payAtRazorpay(app(OnlinePayments::class)->start($order));

        $this->webhook('payment.captured', ['payment' => $payment], 'evt_1', 'not-the-signature')->assertStatus(400);
        $this->webhook('payment.captured', ['payment' => $payment], 'evt_1', '')->assertStatus(400);
        // Without a webhook secret nothing is believed, not even what is signed with an empty one.
        $this->paymentConf(['razorpay_webhook_secret' => '']);
        $this->webhook('payment.captured', ['payment' => $payment], 'evt_1', hash_hmac('sha256', '', ''))->assertStatus(400);

        $this->assertFalse($order->fresh()->isPaid());
        $this->assertSame(0, GatewayMessage::query()->count());
    }

    public function test_a_wrong_answer_from_the_window_pays_nothing(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $order = $this->makeOrder($club, $this->makeUser());
        $row = app(OnlinePayments::class)->start($order);
        $payment = $this->payAtRazorpay($row);

        // Made up.
        $this->postJson('/payment/checkout/'.$row->uid.'/confirm', ['payment_id' => $payment['id'], 'signature' => str_repeat('a', 64)])->assertStatus(422);
        // Another order's payment.
        $other = $this->payAtRazorpay($row, ['id' => 'pay_OTHER', 'order_id' => 'order_OTHER']);
        $this->postJson('/payment/checkout/'.$row->uid.'/confirm', ['payment_id' => $other['id'], 'signature' => $this->windowSignature($row, $other['id'])])->assertOk()->assertJson(['status' => 'created']);
        // Less than asked.
        $less = $this->payAtRazorpay($row, ['id' => 'pay_LESS', 'amount' => 100]);
        $this->postJson('/payment/checkout/'.$row->uid.'/confirm', ['payment_id' => $less['id'], 'signature' => $this->windowSignature($row, $less['id'])])->assertOk()->assertJson(['status' => 'created']);

        $this->assertFalse($order->fresh()->isPaid());
        $this->assertSame([], $this->ledger($club->id));
        $this->assertStringContainsString('differs', (string) $row->fresh()->error);
    }

    public function test_an_authorised_payment_is_taken(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $order = $this->makeOrder($club, $this->makeUser());
        $row = $this->paidOnline($order, ['status' => 'authorized']);
        $this->assertSame(GatewayOrder::STATUS_PAID, $row->status);
        $this->assertTrue($order->fresh()->isPaid());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/capture') && $r['amount'] === 60000);
    }

    public function test_razorpay_down_when_confirming_is_finished_later(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $order = $this->makeOrder($club, $this->makeUser());
        $row = app(OnlinePayments::class)->start($order);
        $payment = $this->payAtRazorpay($row);

        $this->razorpayDown = true;
        $this->postJson('/payment/checkout/'.$row->uid.'/confirm', ['payment_id' => $payment['id'], 'signature' => $this->windowSignature($row, $payment['id'])])
            ->assertOk()->assertJson(['status' => 'created']);
        $this->assertFalse($order->fresh()->isPaid());

        $this->razorpayDown = false;
        // Too new: may be being paid right now.
        $this->artisan('payment:sync-online')->expectsOutputToContain('Checked 0')->assertSuccessful();
        $this->travel(10)->minutes();
        $this->artisan('payment:sync-online')->expectsOutputToContain('Checked 1, confirmed 1')->assertSuccessful();
        $this->assertTrue($order->fresh()->isPaid());
    }

    public function test_one_payment_the_gateway_refuses_does_not_stop_the_sync(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $online = app(OnlinePayments::class);
        $first = $this->makeOrder($club, $this->makeUser());
        $bad = $this->payAtRazorpay($online->start($first), ['status' => 'authorized']);
        $this->razorpayRefusesCapture[] = $bad['id'];
        $second = $this->makeOrder($club, $this->makeUser());
        $this->payAtRazorpay($online->start($second));

        $this->travel(10)->minutes();
        // The first (older) is refused: the second is still confirmed, and the run says so.
        $this->artisan('payment:sync-online')->expectsOutputToContain('Checked 2, confirmed 1, 1 could not be checked')->assertFailed();
        $this->assertFalse($first->fresh()->isPaid());
        $this->assertTrue($second->fresh()->isPaid());
    }

    public function test_a_checkout_used_again_days_later_is_still_synced(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $online = app(OnlinePayments::class);
        $order = $this->makeOrder($club, $this->makeUser());
        $row = $online->start($order);

        // Opened again five days later: the same checkout, paid, and the window's answer lost.
        $this->travel(5)->days();
        $again = $online->start($order->fresh());
        $this->assertSame($row->id, $again->id);
        $this->payAtRazorpay($again);

        $this->travel(10)->minutes();
        $this->artisan('payment:sync-online')->expectsOutputToContain('Checked 1, confirmed 1')->assertSuccessful();
        $this->assertTrue($order->fresh()->isPaid());
    }

    public function test_razorpay_down_when_starting_leaves_the_order_changeable(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $order = $this->makeOrder($club, $this->makeUser());
        $this->razorpayDown = true;

        $this->get(CheckoutLinks::for($order))->assertOk()->assertSee('could not be reached')->assertDontSee('checkout.razorpay.com');
        $this->assertTrue($order->fresh()->isChangeable());
        $this->expectException(GatewayException::class);
        app(OnlinePayments::class)->start($order->fresh());
    }

    public function test_paying_twice_or_after_a_cancel_is_to_give_back(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $online = app(OnlinePayments::class);

        $cash = $this->makeOrder($club, $this->makeUser());
        $row = $online->start($cash);
        app(OrderService::class)->markPaid($cash->fresh(), 'Cash at the desk', 1);
        $this->webhook('payment.captured', ['payment' => $this->payAtRazorpay($row)])->assertOk();
        $this->assertSame([GatewayOrder::STATUS_REFUND_DUE, 'The order was already paid.'], [$row->fresh()->status, $row->fresh()->error]);

        $gone = $this->makeOrder($club, $this->makeUser());
        $row2 = $online->start($gone);
        app(OrderService::class)->cancel($gone->fresh(), 'No', 1);
        $this->webhook('payment.captured', ['payment' => $payment = $this->payAtRazorpay($row2)])->assertOk();
        $this->assertSame(GatewayOrder::STATUS_REFUND_DUE, $row2->fresh()->status);
        $this->assertSame(Order::STATUS_CANCELLED, $gone->fresh()->status);

        // Neither is the organisation's money.
        $this->assertSame([], $this->ledger($club->id));

        // Listed for the super-admin until given back.
        $admin = $this->makeUser('super-admin');
        $this->actingAs($admin)->get('/payment/online')->assertOk()->assertSee($cash->reference)->assertSee($gone->reference);
        $this->webhook('refund.processed', ['refund' => ['id' => 'rfnd_1', 'payment_id' => $payment['id'], 'amount' => 60000]])->assertOk();
        $this->assertSame('600.00', $row2->fresh()->refunded);
        $this->actingAs($admin)->get('/payment/online')->assertOk()->assertDontSee($gone->reference);
        $this->assertSame([], $this->ledger($club->id));
    }

    public function test_a_payment_to_give_back_adds_up_refunds_in_parts_once_each(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $cash = $this->makeOrder($club, $this->makeUser());
        $row = app(OnlinePayments::class)->start($cash);
        app(OrderService::class)->markPaid($cash->fresh(), 'Cash at the desk', 1);
        $this->webhook('payment.captured', ['payment' => $payment = $this->payAtRazorpay($row)])->assertOk();
        $this->assertSame(GatewayOrder::STATUS_REFUND_DUE, $row->fresh()->status);
        $refund = fn ($id, $amount) => ['refund' => ['id' => $id, 'payment_id' => $payment['id'], 'amount' => $amount]];

        $this->webhook('refund.processed', $refund('rfnd_a', 30000), 'evt_1')->assertOk();
        $this->webhook('refund.processed', $refund('rfnd_a', 30000), 'evt_2')->assertOk(); // told twice
        $this->assertSame('300.00', $row->fresh()->refunded);
        $this->webhook('refund.processed', $refund('rfnd_b', 30000), 'evt_3')->assertOk();
        $this->assertSame('600.00', $row->fresh()->refunded);
        $this->webhook('refund.processed', $refund('rfnd_c', 30000), 'evt_4')->assertOk(); // never more than paid
        $this->assertSame('600.00', $row->fresh()->refunded);
        $this->assertSame([], $this->ledger($club->id));
    }

    public function test_refunds_come_out_of_the_organisation_s_money_once(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $row = $this->paidOnline($this->makeOrder($club, $this->makeUser()));
        $refund = fn ($id, $amount) => ['refund' => ['id' => $id, 'payment_id' => $row->gateway_payment_id, 'amount' => $amount]];

        $this->webhook('refund.processed', $refund('rfnd_1', 20000), 'evt_a')->assertOk();
        // The same refund told twice.
        $this->webhook('refund.processed', $refund('rfnd_1', 20000), 'evt_b')->assertOk();
        $this->assertSame(385.84, app(Ledger::class)->balance($club->id)['balance']);
        // The rest, and never more than the order.
        $this->webhook('refund.processed', $refund('rfnd_2', 99999), 'evt_c')->assertOk();
        $this->assertSame(['600.00', -14.16], [$row->fresh()->refunded, app(Ledger::class)->balance($club->id)['balance']]);
        $this->assertSame(0.0, app(Ledger::class)->balance($club->id)['available']);
    }

    public function test_a_payment_with_test_keys_pays_the_order_but_is_no_money(): void
    {
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $this->razorpayOn(['razorpay_key_id' => 'rzp_test_ABC123']);
        $order = $this->makeOrder($club, $this->makeUser());
        $this->get(CheckoutLinks::for($order))->assertOk()->assertSee('Test mode');
        $row = $this->paidOnline($order);
        $this->assertTrue($order->fresh()->isPaid());
        $none = ['collected' => 0.0, 'fees' => 0.0, 'refunded' => 0.0, 'withdrawn' => 0.0, 'waiting' => 0.0, 'balance' => 0.0, 'available' => 0.0, 'upcoming' => 0.0];
        $this->assertEquals($none, app(Ledger::class)->balance($club->id));

        // Live now: only what is paid with the live keys counts, a refund of the test payment too.
        $this->paymentConf(['razorpay_key_id' => 'rzp_live_ABC123']);
        $this->paidOnline($this->makeOrder($club, $this->makeUser(), 1000));
        $this->webhook('refund.processed', ['refund' => ['id' => 'rfnd_t', 'payment_id' => $row->gateway_payment_id, 'amount' => 60000]])->assertOk();
        $balance = app(Ledger::class)->balance($club->id);
        $this->assertSame([1000.0, 0.0, 976.4], [$balance['collected'], $balance['refunded'], $balance['balance']]);

        // The Money page's list and the report: the live payment and its fee.
        $this->assertCount(2, $this->actingAs($this->makeUser('super-admin'))->getJson('/payment/money/'.$club->uid.'/data')->assertOk()->json('response_schema.data'));
        $this->assertSame(2, (new MoneyReport)->query(new ReportScope([$club->id]))->count());
    }

    public function test_a_refund_told_before_its_payment_is_still_taken(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $online = app(OnlinePayments::class);
        $refund = fn (string $id, array $payment, int $amount) => ['refund' => ['id' => $id, 'payment_id' => $payment['id'], 'amount' => $amount]];

        // All of it given back, and Razorpay tells that first.
        $order = $this->makeOrder($club, $this->makeUser());
        $row = $online->start($order);
        $paid = $this->payAtRazorpay($row);
        $this->razorpayPayments[$paid['id']]['status'] = 'refunded';
        $this->webhook('refund.processed', $refund('rfnd_1', $paid, 60000), 'evt_1')->assertOk();
        $this->webhook('payment.captured', ['payment' => $paid], 'evt_2')->assertOk();
        $this->assertSame([['collection', 600.0], ['gateway_fee', -14.16], ['refund', -600.0]], $this->ledger($club->id));
        $this->assertSame([GatewayOrder::STATUS_PAID, '600.00'], [$row->fresh()->status, $row->fresh()->refunded]);

        // Razorpay can't be asked just now: not handled, so it is told again and taken then.
        $row = $online->start($this->makeOrder($club, $this->makeUser()));
        $paid = $this->payAtRazorpay($row);
        $this->razorpayDown = true;
        $this->webhook('refund.processed', $refund('rfnd_2', $paid, 10000), 'evt_3')->assertStatus(500);
        $this->assertNull(GatewayMessage::query()->where('event_id', 'evt_3')->value('handled_at'));
        $this->razorpayDown = false;
        $this->webhook('refund.processed', $refund('rfnd_2', $paid, 10000), 'evt_3')->assertOk();
        $this->assertSame('100.00', $row->fresh()->refunded);

        // Another use of the same Razorpay account: nothing to do.
        $this->razorpayPayments['pay_other'] = ['id' => 'pay_other', 'order_id' => 'order_other', 'status' => 'captured', 'amount' => 5000, 'currency' => 'INR'];
        $this->webhook('refund.processed', $refund('rfnd_3', ['id' => 'pay_other'], 5000), 'evt_4')->assertOk();
        $this->assertSame(0, LedgerEntry::query()->where('key', 'refund:rfnd_3')->count());
    }

    public function test_a_failed_try_is_noted_and_can_be_tried_again(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $order = $this->makeOrder($club, $this->makeUser());
        $row = app(OnlinePayments::class)->start($order);
        $failed = $this->payAtRazorpay($row, ['id' => 'pay_FAILED', 'status' => 'failed', 'error_description' => 'Payment was declined by the bank']);

        $this->webhook('payment.failed', ['payment' => $failed])->assertOk();
        $this->assertSame([GatewayOrder::STATUS_CREATED, 'Payment was declined by the bank'], [$row->fresh()->status, $row->fresh()->error]);
        $this->assertTrue(app(OnlinePayments::class)->offeredFor($order->fresh()));
        $this->assertSame(GatewayOrder::STATUS_PAID, $this->paidOnline($order->fresh())->status);
        $this->assertNull($row->fresh()->error);
    }

    public function test_the_checkout_link_can_t_be_changed_and_returns_only_to_us(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $order = $this->makeOrder($club, $this->makeUser());

        $this->get('/payment/checkout/'.$order->uid)->assertForbidden();
        $this->get(CheckoutLinks::for($order).'x')->assertForbidden();
        $this->travel(2)->hours();
        $old = CheckoutLinks::for($order);
        $this->travel(2)->hours();
        $this->get($old)->assertForbidden();

        $this->assertSame('/pay/1', CheckoutLinks::safeReturn('/pay/1'));
        $this->assertSame('shoz://payments/1', CheckoutLinks::safeReturn('shoz://payments/1'));
        $this->assertSame(url('/pay/1'), CheckoutLinks::safeReturn(url('/pay/1')));
        foreach (['https://evil.test/x', '//evil.test', '/\\evil.test', 'javascript://%0aalert(1)', 'data://x', rtrim(url('/'), '/').'.evil.test/', '', "/a\nb"] as $bad) {
            $this->assertNull(CheckoutLinks::safeReturn($bad), $bad);
        }
    }

    public function test_the_apps_get_a_link_to_the_payment_page(): void
    {
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $me = $this->makeUser();
        $order = $this->makeOrder($club, $me);
        Sanctum::actingAs($me);

        // Off: nothing offered.
        $this->assertNull($this->getJson('/api/payment/v1/me/payments/'.$order->uid)->assertOk()->json('response_schema.data.online'));
        $this->postJson('/api/payment/v1/me/payments/'.$order->uid.'/checkout')->assertStatus(422);

        $this->razorpayOn();
        $detail = $this->getJson('/api/payment/v1/me/payments/'.$order->uid)->assertOk()->json('response_schema.data');
        $this->assertEquals(['amount' => 600, 'amount_label' => '₹600', 'fee' => 0, 'fee_label' => null], $detail['online']);
        $this->assertNull($detail['receipt_url']);
        // Asking for the link fixes nothing yet.
        $url = $this->postJson('/api/payment/v1/me/payments/'.$order->uid.'/checkout', ['return' => 'shoz://payments/'.$order->uid])->assertOk()->json('response_schema.data.url');
        $this->assertTrue($order->fresh()->isChangeable());
        $this->get($url)->assertOk()->assertSee('checkout.razorpay.com')->assertSee('shoz:', false);

        // Someone else's order.
        Sanctum::actingAs($this->makeUser());
        $this->postJson('/api/payment/v1/me/payments/'.$order->uid.'/checkout')->assertNotFound();

        Sanctum::actingAs($me);
        $this->paidOnline($order->fresh());
        $paid = $this->getJson('/api/payment/v1/me/payments/'.$order->uid)->assertOk()->json('response_schema.data');
        $this->assertSame(['paid', null, 'Online'], [$paid['status'], $paid['online'], $paid['payments'][0]['kind_label']]);
        $this->assertNotNull($paid['receipt_url']);
        $this->postJson('/api/payment/v1/me/payments/'.$order->uid.'/checkout')->assertStatus(422);
    }

    public function test_the_pay_page_offers_online_next_to_upi(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        PaymentMethod::create(['organisation_id' => $club->id, 'kind' => PaymentMethod::KIND_UPI, 'label' => 'UPI', 'is_active' => true, 'upi_id' => 'ttv.alumni@okaxis']);
        $buyer = $this->makeUser();
        $order = $this->makeOrder($club, $buyer);
        app(OrderService::class)->startPayment($order, $buyer->id);

        $this->actingAs($buyer)->get('/pay/'.$order->uid)->assertOk()->assertSee('Pay online')->assertSee('/payment/checkout/'.$order->uid)->assertSee('ttv.alumni@okaxis');
        $this->paidOnline($order->fresh());
        $this->actingAs($buyer)->get('/pay/'.$order->uid)->assertOk()->assertDontSee('/payment/checkout/')->assertSee('/payment/receipts/'.$order->uid);
    }

    public function test_a_proof_waiting_is_set_aside_when_the_order_is_paid_online(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $order = $this->makeOrder($club, $this->makeUser());
        $row = app(OnlinePayments::class)->start($order);
        $proof = Payment::create(['organisation_id' => $club->id, 'order_id' => $order->id, 'kind' => 'upi', 'amount' => 600, 'currency' => 'INR', 'utr' => '412345678901', 'status' => Payment::STATUS_SUBMITTED]);

        $this->webhook('payment.captured', ['payment' => $this->payAtRazorpay($row)])->assertOk();
        $this->assertSame([Payment::STATUS_REJECTED, 'Paid online'], [$proof->fresh()->status, $proof->fresh()->reason]);
        $this->assertTrue($order->fresh()->isPaid());
    }

    public function test_payers_wait_in_line_only_while_the_database_changes(): void
    {
        $this->freezeSecond();
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $paying = $this->makeOrder($club, $this->makeUser(), 600);
        $new = $this->makeOrder($club, $this->makeUser(), 600);
        $new->forceFill(['reference' => 'TTV-MEET-0002', 'pay_by' => now()->addMinutes(10)])->save();
        $this->get(CheckoutLinks::for($paying))->assertOk()->assertSee('checkout.razorpay.com');
        $row = GatewayOrder::query()->sole();
        $payment = $this->payAtRazorpay($row);
        $answer = ['payment_id' => $payment['id'], 'signature' => $this->windowSignature($row, $payment['id'])];

        try {
            Deploying::pause();
            $this->artisan('down')->assertSuccessful();
            $this->get('/login')->assertStatus(503);

            // Someone new: in line, although the site is closed; nothing started at Razorpay.
            $this->get(CheckoutLinks::for($new))->assertOk()->assertSee('next in line')->assertSee('updating Payments')->assertDontSee('checkout.razorpay.com');
            $this->getJson('/payment/checkout-ready')->assertExactJson(['ready' => false]);
            $this->assertSame(1, GatewayOrder::query()->count());

            // Paid at Razorpay just now: not taken in yet, the page asks again; so does Razorpay itself.
            $this->postJson('/payment/checkout/'.$row->uid.'/confirm', $answer)->assertStatus(503);
            $this->webhook('payment.captured', ['payment' => $payment])->assertStatus(503);
            $this->assertFalse($paying->fresh()->isPaid());

            // The time to pay stands still, and goes on afterwards.
            $this->travel(15)->minutes();
            $this->assertTrue($new->fresh()->isPayable());
            $this->artisan('up')->assertSuccessful();
            Deploying::resume();
        } finally {
            @unlink(storage_path('app/deploying'));
            $this->artisan('up');
        }

        $this->assertSame(10, (int) round(now()->diffInMinutes($new->fresh()->pay_by)));
        $this->getJson('/payment/checkout-ready')->assertExactJson(['ready' => true]);
        $this->get(CheckoutLinks::for($new))->assertOk()->assertSee('checkout.razorpay.com');
        $this->postJson('/payment/checkout/'.$row->uid.'/confirm', $answer)->assertOk()->assertJson(['status' => 'paid']);
        $this->assertTrue($paying->fresh()->isPaid());
    }

    public function test_a_payment_whose_answer_was_lost_in_a_deploy_is_confirmed_right_after_it_once(): void
    {
        $this->razorpayOn();
        $club = $this->makeOrganisation();
        $this->takesOnline($club);
        $order = $this->makeOrder($club, $this->makeUser(), 600);
        $this->get(CheckoutLinks::for($order))->assertOk();
        $row = GatewayOrder::query()->sole();
        $payment = $this->payAtRazorpay($row);

        $this->artisan('payment:sync-online')->assertSuccessful(); // the usual check leaves the last minutes alone
        $this->assertFalse($order->fresh()->isPaid());
        $this->artisan('payment:sync-online', ['--now' => true])->assertSuccessful();
        $this->assertTrue($order->fresh()->isPaid());

        // The page's answer comes after all: nothing is paid twice.
        $this->postJson('/payment/checkout/'.$row->uid.'/confirm', ['payment_id' => $payment['id'], 'signature' => $this->windowSignature($row, $payment['id'])])->assertOk()->assertJson(['status' => 'paid']);
        $this->assertSame(1, Payment::query()->where('order_id', $order->id)->count());
    }
}
