<?php

namespace Iquesters\Payment\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Payment\Models\PaymentMethod;
use Iquesters\Payment\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

/** My payments for the apps: /api/payment/v1/me/payments (list, one, go on to pay, send the details). */
class MyPaymentsApiTest extends TestCase
{
    public function test_signed_out_is_refused(): void
    {
        $this->getJson('/api/payment/v1/me/payments')->assertUnauthorized();
    }

    public function test_the_list_has_only_my_orders_with_things_to_pay_first(): void
    {
        $club = $this->makeOrganisation('Alpha Alumni');
        $me = $this->makeUser();
        $paid = $this->makeOrder($club, $me, 300);
        app(OrderService::class)->markPaid($paid, 'Verified', 1);
        $toPay = $this->makeOrder($club, $me, 600);
        $theirs = $this->makeOrder($club, $this->makeUser(), 900);
        $cancelled = $this->makeOrder($club, $me, 50);
        app(OrderService::class)->cancel($cancelled, 'No', $me->id);

        Sanctum::actingAs($me);
        $rows = $this->getJson('/api/payment/v1/me/payments')->assertOk()->json('response_schema.data');
        $this->assertSame([$toPay->uid, $paid->uid], array_column($rows, 'uid'));
        $this->assertSame(['To pay', true, '₹600', 'Alpha Alumni'], [$rows[0]['status_label'], $rows[0]['to_pay'], $rows[0]['amount_label'], $rows[0]['organisation']]);
        $this->assertSame(['Paid', false], [$rows[1]['status_label'], $rows[1]['to_pay']]);

        $this->assertSame([$paid->uid], array_column($this->getJson('/api/payment/v1/me/payments?status=paid')->json('response_schema.data'), 'uid'));
        $this->assertSame([$toPay->uid], array_column($this->getJson('/api/payment/v1/me/payments?status=pending')->json('response_schema.data'), 'uid'));

        // Someone else's order: not found.
        $this->getJson('/api/payment/v1/me/payments/'.$theirs->uid)->assertNotFound();
        $this->postJson('/api/payment/v1/me/payments/'.$theirs->uid.'/start')->assertNotFound();

        // My cancelled order is out of the list, but opening it says what happened (not "not found").
        $this->getJson('/api/payment/v1/me/payments/'.$cancelled->uid)->assertOk()
            ->assertJsonPath('response_schema.data.status', 'cancelled')
            ->assertJsonPath('response_schema.data.can_pay', false)
            ->assertJsonPath('response_schema.data.not_payable_reason', 'This order is cancelled.');
        $this->postJson('/api/payment/v1/me/payments/'.$cancelled->uid.'/start')->assertNotFound();
    }

    public function test_an_order_cancelled_when_its_time_to_pay_ran_out_says_so(): void
    {
        $club = $this->makeOrganisation('Alpha Alumni');
        $me = $this->makeUser();
        $order = $this->makeOrder($club, $me, 400);
        app(OrderService::class)->payBy($order, now()->addMinutes(25));
        Sanctum::actingAs($me);
        $this->assertNull($this->getJson('/api/payment/v1/me/payments/'.$order->uid)->json('response_schema.data.not_payable_reason'));

        // The time runs out and the order is cancelled (as the event's booking job does).
        $this->travel(26)->minutes();
        app(OrderService::class)->cancel($order->fresh(), 'Not paid in time');
        $detail = $this->getJson('/api/payment/v1/me/payments/'.$order->uid)->assertOk()->json('response_schema.data');
        $this->assertSame(['cancelled', "Time's up", false], [$detail['status'], $detail['status_label'], $detail['can_pay']]);
        $this->assertStringStartsWith("Time's up! This was held for you", $detail['not_payable_reason']);
        $this->assertStringEndsWith("send the organisers your reference {$order->reference}.", $detail['not_payable_reason']);
        $this->assertNull($detail['pay_by']);
    }

    public function test_paying_in_the_app_go_on_to_pay_then_send_the_transaction_id(): void
    {
        $club = $this->makeOrganisation('Alpha Alumni');
        PaymentMethod::create([
            'organisation_id' => $club->id, 'kind' => PaymentMethod::KIND_UPI, 'label' => 'UPI', 'is_active' => true,
            // The transaction ID is enough here (a screenshot is required by default).
            'settings' => ['upi_id' => 'alpha.alumni@okaxis', 'payee_name' => 'Alpha Alumni', 'proof_field' => 'optional'],
        ]);
        $me = $this->makeUser();
        $order = $this->makeOrder($club, $me, 1200);
        Sanctum::actingAs($me);

        $detail = $this->getJson('/api/payment/v1/me/payments/'.$order->uid)->assertOk()->json('response_schema.data');
        $this->assertTrue($detail['can_pay']);
        $this->assertTrue($detail['changeable']);
        $this->assertSame('alpha.alumni@okaxis', $detail['upi']['upi_id']);
        $this->assertStringContainsString('am=1200.00', $detail['upi']['link']);
        $this->assertSame('Meet pass', $detail['items'][0]['description']);
        $this->assertSame(['utr' => 'required', 'screenshot' => 'optional'], $detail['proof_fields']);

        $started = $this->postJson('/api/payment/v1/me/payments/'.$order->uid.'/start')->assertOk()->json('response_schema.data');
        $this->assertFalse($started['changeable']);

        $this->postJson('/api/payment/v1/me/payments/'.$order->uid.'/proof', ['utr' => 'no'])
            ->assertStatus(422)->assertJsonValidationErrors('utr', 'response_schema.errors');
        $sent = $this->postJson('/api/payment/v1/me/payments/'.$order->uid.'/proof', ['utr' => '412345678901'])->assertOk()->json('response_schema.data');
        $this->assertSame(['under_review', 'Being checked', false], [$sent['status'], $sent['status_label'], $sent['can_pay']]);
        $this->assertSame('412345678901', $sent['payments'][0]['utr']);
        $this->assertSame(Order::STATUS_UNDER_REVIEW, $order->fresh()->status);

        // Sent once: it can't be sent again while it is checked.
        $this->postJson('/api/payment/v1/me/payments/'.$order->uid.'/proof', ['utr' => '412345678902'])
            ->assertStatus(422)->assertJsonValidationErrors('utr', 'response_schema.errors');
    }

    public function test_a_screenshot_when_the_organisation_wants_one(): void
    {
        $club = $this->makeOrganisation('Alpha Alumni');
        PaymentMethod::create([
            'organisation_id' => $club->id, 'kind' => PaymentMethod::KIND_UPI, 'label' => 'UPI', 'is_active' => true,
            'settings' => ['upi_id' => 'alpha.alumni@okaxis', 'proof_field' => 'required'],
        ]);
        Storage::fake('local');
        $me = $this->makeUser();
        $order = $this->makeOrder($club, $me, 600);
        Sanctum::actingAs($me);

        $this->post('/api/payment/v1/me/payments/'.$order->uid.'/proof', ['utr' => '412345678901'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('proof', 'response_schema.errors');
        $sent = $this->post('/api/payment/v1/me/payments/'.$order->uid.'/proof', [
            'utr' => '412345678901',
            'proof' => UploadedFile::fake()->image('paid.jpg'),
        ], ['Accept' => 'application/json'])->assertOk()->json('response_schema.data');
        $this->assertSame('under_review', $sent['status']);
    }
}
