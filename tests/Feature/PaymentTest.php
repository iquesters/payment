<?php

namespace Iquesters\Payment\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Iquesters\Commerce\Events\OrderPaid;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Models\PaymentMethod;
use Iquesters\Payment\Support\PaymentAccess;
use Iquesters\Payment\Support\PaymentForms;
use Iquesters\Payment\Support\UpiLink;
use Iquesters\Payment\Tests\TestCase;

/** The pay page, proof, verification, desk payments, settings and who may do what. */
class PaymentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function upi(Organisation $organisation): PaymentMethod
    {
        return PaymentMethod::create([
            'organisation_id' => $organisation->id,
            'kind' => PaymentMethod::KIND_UPI,
            'label' => 'UPI',
            'is_active' => true,
            'upi_id' => 'ttv.alumni@okaxis', 'payee_name' => 'TTV Alumni', 'instructions' => 'Pay once.',
        ]);
    }

    private function sendProof(Order $order, $user, string $utr = '412345678901')
    {
        return $this->actingAs($user)->post('/pay/'.$order->uid, [
            'utr' => $utr,
            'proof' => UploadedFile::fake()->image('paid.png'),
        ], ['Accept' => 'application/json']);
    }

    public function test_the_upi_link_has_the_exact_amount_and_the_reference(): void
    {
        $organisation = $this->makeOrganisation();
        $order = $this->makeOrder($organisation, null, 1200);

        // "@" as written: UPI apps (Google Pay) don't decode %40 and the payment fails.
        $this->assertSame('upi://pay?pa=ttv.alumni@okaxis&pn=TTV%20Alumni&am=1200.00&cu=INR&tn=TTV-MEET-0001', UpiLink::for($this->upi($organisation), $order));
        $this->assertTrue(UpiLink::isValidId('rahul.sen@okaxis'));
        $this->assertFalse(UpiLink::isValidId('rahul sen'));
        // A mobile-number UPI ID works; typed with spaces or capitals, it's tidied first.
        $this->assertTrue(UpiLink::isValidId('9876543210@ybl'));
        $this->assertSame('9876543210@ybl', UpiLink::normalise(' 98765 43210@YBL '));
        $this->assertFalse(UpiLink::isValidId('9876543210'));
    }

    public function test_the_buyer_sees_the_pay_page_and_others_do_not(): void
    {
        $organisation = $this->makeOrganisation();
        $this->upi($organisation);
        $buyer = $this->memberOf($organisation);
        $order = $this->makeOrder($organisation, $buyer);

        // First the order to check, with the warning; no QR yet.
        $this->actingAs($buyer)->get('/pay/'.$order->uid.'?return=/events')
            ->assertOk()->assertSee('TTV-MEET-0001')->assertSee('Check your order before paying')->assertSee("this order can't be changed", false)
            ->assertSee('Please check your Spam or Junk folder')
            ->assertSee(PaymentForms::START)->assertDontSee('upi-qr', false);
        $this->actingAs($this->memberOf($organisation))->get('/pay/'.$order->uid)->assertNotFound();

        // "Continue to payment": the order is fixed; now the QR and the details form.
        $this->actingAs($buyer)->postJson('/pay/'.$order->uid.'/start')->assertOk()->assertJsonPath('success', true);
        $this->assertFalse($order->fresh()->isChangeable());
        $this->actingAs($buyer)->get('/pay/'.$order->uid)
            ->assertOk()->assertSee('ttv.alumni@okaxis')->assertSee('upi-qr', false)->assertDontSee('Check your order before paying');
    }

    public function test_each_organisation_chooses_what_payers_send(): void
    {
        $organisation = $this->makeOrganisation();
        $admin = $this->memberOf($organisation, 'admin');
        $buyer = $this->memberOf($organisation);
        $this->upi($organisation);
        $settings = ['upi_enabled' => true, 'upi_id' => 'ttv.alumni@okaxis', 'payee_name' => 'TTV Alumni'];

        // Default: both required (as before).
        $order = $this->makeOrder($organisation, $buyer);
        $this->actingAs($buyer)->post('/pay/'.$order->uid, [], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['utr', 'proof']);

        // The organisation doesn't ask for the UTR; the screenshot is optional.
        $this->actingAs($admin)->putJson('/payment/settings/'.$organisation->uid, $settings + ['utr_field' => 'hidden', 'proof_field' => 'optional'])->assertOk();
        $this->actingAs($admin)->followingRedirects()->get('/payment/settings/'.$organisation->uid)->assertOk();
        $form = json_decode(DB::table('form_schemas')->where('slug', PaymentForms::proofSlug($organisation->uid))->value('schema'), true);
        $this->assertSame(['proof', 'paid_on'], array_column($form['fields'], 'id'));
        $this->assertFalse($form['fields'][0]['required']);

        // The pay page uses that form and says so; sending nothing but the date is accepted, no UTR kept.
        $this->actingAs($buyer)->postJson('/pay/'.$order->uid.'/start')->assertOk();
        $this->actingAs($buyer)->get('/pay/'.$order->uid)->assertOk()->assertSee(PaymentForms::proofSlug($organisation->uid))->assertSee('attach a screenshot if you can')->assertDontSee('enter the transaction ID');
        $this->actingAs($buyer)->post('/pay/'.$order->uid, ['utr' => 'ignored', 'paid_on' => now()->toDateString()], ['Accept' => 'application/json'])->assertOk();
        $this->assertNull(Payment::query()->where('order_id', $order->id)->sole()->utr);

        // UTR optional: the field is there, not required.
        $this->actingAs($admin)->putJson('/payment/settings/'.$organisation->uid, $settings + ['utr_field' => 'optional', 'proof_field' => 'required'])->assertOk();
        $form = json_decode(DB::table('form_schemas')->where('slug', PaymentForms::proofSlug($organisation->uid))->value('schema'), true);
        $this->assertSame([false, true], [$form['fields'][0]['required'], $form['fields'][1]['required']]);
    }

    public function test_sending_the_details_fixes_the_order_even_without_continue(): void
    {
        $organisation = $this->makeOrganisation();
        $this->upi($organisation);
        $buyer = $this->memberOf($organisation);
        $order = $this->makeOrder($organisation, $buyer);
        $this->assertTrue($order->isChangeable());

        $this->sendProof($order, $buyer)->assertOk();
        $this->assertNotNull($order->fresh()->payment_started_at);
    }

    public function test_the_same_item_twice_shows_once_with_its_count(): void
    {
        $organisation = $this->makeOrganisation();
        $this->upi($organisation);
        $buyer = $this->memberOf($organisation);
        $pass = $this->makeProduct($organisation, ['name' => 'Pass', 'price' => 600]);
        $child = $this->makeProduct($organisation, ['name' => 'Child', 'price' => 0]);
        // One line per person (as an event registration makes them).
        $order = app(OrderService::class)->create($organisation, ['user_id' => $buyer->id, 'name' => 'Rahul'], [
            ['product' => $pass, 'meta' => ['person' => 'Rahul']],
            ['product' => $pass, 'meta' => ['person' => 'Priya', 'member_details' => ['summary' => 'ISC 2005']]],
            ['product' => $child, 'meta' => ['person' => 'Tutun']],
            // A bundle's second line for the same person (her membership) carries the same details.
            ['product' => $this->makeProduct($organisation, ['name' => 'Membership 2027', 'price' => 0]), 'meta' => ['person' => 'Priya', 'member_details' => ['summary' => 'ISC 2005']]],
        ], ['prefix' => 'TTV-MEET']);

        $this->actingAs($buyer)->get('/pay/'.$order->uid)->assertOk()
            ->assertSee('2 × Pass')->assertDontSee('1 × Pass')->assertSee('1 × Child')
            ->assertSee('INR 1,200.00');

        // The admin's summary of the payment too.
        $this->sendProof($order, $buyer)->assertOk();
        $payment = Payment::query()->where('order_id', $order->id)->sole();
        $summary = $this->actingAs($this->memberOf($organisation, 'admin'))->get('/payment/payments/'.$payment->uid.'/summary');
        // Each member once (not once per line of their bundle).
        $this->assertSame(1, substr_count($summary->getContent(), 'ISC 2005'));
        $summary->assertOk()
            ->assertSee('2 × Pass')->assertDontSee('1 × Pass')->assertSee('1 × Child')
            // A member's details given at registration (e.g. their batch).
            ->assertSee('Members')->assertSee('Priya')->assertSee('ISC 2005');
    }

    public function test_sending_proof_puts_the_order_under_review_and_a_used_utr_is_refused(): void
    {
        $organisation = $this->makeOrganisation();
        $this->upi($organisation);
        $buyer = $this->memberOf($organisation);
        $order = $this->makeOrder($organisation, $buyer);

        $this->sendProof($order, $buyer, '4123 4567 8901')->assertOk()->assertJson(['success' => true]);

        $payment = Payment::query()->where('order_id', $order->id)->sole();
        $this->assertSame(['412345678901', '600.00', Payment::STATUS_SUBMITTED], [$payment->utr, $payment->amount, $payment->status]);
        Storage::disk('local')->assertExists($payment->proof_path);
        $this->assertSame(Order::STATUS_UNDER_REVIEW, $order->fresh()->status);

        // Under review: no second proof; another order can't reuse the UTR.
        $this->sendProof($order, $buyer, '999999999999')->assertStatus(422);
        $other = $this->makeOrder($organisation, $buyer);
        $this->sendProof($other, $buyer)->assertStatus(422)->assertJsonPath('errors.utr.0', 'This UTR was already used for another payment. Check the number, or contact the organisers.');

        // The UTR and screenshot are required.
        $this->actingAs($buyer)->post('/pay/'.$other->uid, [], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['utr', 'proof']);
    }

    public function test_an_org_admin_verifies_and_the_order_is_paid(): void
    {
        Event::fake([OrderPaid::class]);
        $organisation = $this->makeOrganisation();
        $this->upi($organisation);
        $buyer = $this->memberOf($organisation);
        $admin = $this->memberOf($organisation, 'admin');
        $order = $this->makeOrder($organisation, $buyer);
        $this->sendProof($order, $buyer);
        $payment = Payment::query()->sole();

        $rows = $this->actingAs($admin)->getJson('/payment/payments/data')->assertOk()->json('response_schema.data');
        $this->assertSame([['TTV-MEET-0001', '1', 'Waiting for verification']], array_map(fn ($r) => [$r['reference'], $r['is_open'], $r['status_label']], $rows));

        // When it was sent: stored in UTC, shown in the viewer's device time zone (cookie iq_tz).
        $payment->forceFill(['created_at' => Carbon::parse('2026-12-01 11:41:00', 'UTC')])->save();
        $row = $this->actingAs($admin)->withCredentials()->withUnencryptedCookie('iq_tz', 'Asia/Kolkata')->getJson('/payment/payments/data')->json('response_schema.data.0');
        $this->assertSame(['1 Dec 2026, 5:11 PM', '1 Dec, 5:11 PM'], [$row['submitted_at'], $row['submitted_at_label']]);
        // …and in the viewer's format: a US-style device with a 24-hour clock.
        $row = $this->actingAs($admin)->withCredentials()->withUnencryptedCookie('iq_fmt', 'mdy-24')->getJson('/payment/payments/data')->json('response_schema.data.0');
        $this->assertSame(['Dec 1, 2026, 17:11', 'Dec 1, 17:11'], [$row['submitted_at'], $row['submitted_at_label']]);
        $this->assertSame('2026-12-01 11:41:00', $payment->fresh()->getRawOriginal('created_at')); // storage untouched
        $this->actingAs($admin)->get('/payment/payments/'.$payment->uid.'/summary')->assertOk()->assertSee('412345678901');
        $this->actingAs($admin)->get('/payment/payments/'.$payment->uid.'/proof')->assertOk();

        $this->actingAs($admin)->postJson('/payment/payments/'.$payment->uid.'/decision', ['decision' => 'verify'])->assertOk();

        $this->assertSame(Payment::STATUS_VERIFIED, $payment->fresh()->status);
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        Event::assertDispatched(OrderPaid::class);
        $this->actingAs($admin)->postJson('/payment/payments/'.$payment->uid.'/decision', ['decision' => 'reject', 'note' => 'x'])->assertStatus(422);
    }

    public function test_a_rejected_payment_can_be_sent_again_with_the_same_utr(): void
    {
        $organisation = $this->makeOrganisation();
        $this->upi($organisation);
        $buyer = $this->memberOf($organisation);
        $admin = $this->memberOf($organisation, 'admin');
        $order = $this->makeOrder($organisation, $buyer);
        $this->sendProof($order, $buyer);
        $payment = Payment::query()->sole();

        // A reason is required.
        $this->actingAs($admin)->postJson('/payment/payments/'.$payment->uid.'/decision', ['decision' => 'reject'])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->actingAs($admin)->postJson('/payment/payments/'.$payment->uid.'/decision', ['decision' => 'reject', 'note' => 'Not in the statement yet'])->assertOk();

        $this->assertSame(Order::STATUS_REJECTED, $order->fresh()->status);
        $this->actingAs($buyer)->get('/pay/'.$order->uid)->assertOk()->assertSee('Not in the statement yet');
        $this->sendProof($order, $buyer)->assertOk();
        $this->assertSame(Order::STATUS_UNDER_REVIEW, $order->fresh()->status);

        // The list's row cards: waiting first, a coloured badge; the resend marked, the rejected one with its reason.
        $rows = collect($this->actingAs($admin)->getJson('/payment/payments/data')->assertOk()->json('response_schema.data'));
        $this->assertSame([['waiting', '2nd attempt', null], ['cancel', null, 'Not in the statement yet']], $rows->map(fn ($r) => [$r['status_tone'], $r['attempt_label'], $r['reason']])->all());
        // The new one's panel lists the earlier, rejected payment.
        $this->actingAs($admin)->get('/payment/payments/'.$rows[0]['uid'].'/summary')->assertOk()
            ->assertSee('Other payments for TTV-MEET-0001')->assertSee('Rejected: Not in the statement yet');

        // The component payment.details: who sent it, the order's items, the rejected one before it.
        $record = $this->actingAs($admin)->getJson('/payment/payments/data/'.$rows[0]['uid'])->assertOk()->json('response_schema.data');
        $this->assertSame([$buyer->name, null, null], [$record['sent_by_label'], $record['checked_by_label'], $record['checked_at_label']]);
        $this->assertNotEmpty($record['items']);
        $this->assertNotSame($record['kind'], $record['method_label'], 'the same word twice');
        $this->assertSame([['Rejected', 'cancel', 'Not in the statement yet']], array_map(fn ($o) => [$o['status_label'], $o['status_tone'], $o['reason']], $record['others']));
        $rejected = $this->getJson('/payment/payments/data/'.$rows[1]['uid'])->assertOk()->json('response_schema.data');
        $this->assertSame(['danger', $admin->name], [$rejected['payment_colour'], $rejected['checked_by_label']]);
        $this->assertNotNull($rejected['checked_at_label']);
    }

    public function test_an_admin_records_cash_by_reference(): void
    {
        $organisation = $this->makeOrganisation();
        $admin = $this->memberOf($organisation, 'admin');
        $order = $this->makeOrder($organisation);

        // Less than the total needs a note.
        $this->actingAs($admin)->postJson('/payment/payments/mark-paid', ['reference' => 'ttv-meet-0001', 'kind' => 'cash', 'amount' => 500])
            ->assertStatus(422)->assertJsonValidationErrors('note');
        $this->actingAs($admin)->postJson('/payment/payments/mark-paid', ['reference' => 'TTV-MEET-0404', 'kind' => 'cash', 'amount' => 600])
            ->assertStatus(422)->assertJsonValidationErrors('reference');

        $this->actingAs($admin)->postJson('/payment/payments/mark-paid', ['reference' => 'ttv-meet-0001', 'kind' => 'cash', 'amount' => 600])->assertCreated();

        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame([PaymentMethod::KIND_CASH, Payment::STATUS_VERIFIED], [Payment::query()->sole()->kind, Payment::query()->sole()->status]);
    }

    public function test_an_admin_records_a_upi_payment_as_the_organisation_asks_for_it(): void
    {
        $organisation = $this->makeOrganisation();
        $upi = $this->upi($organisation);
        $upi->update(['utr_field' => 'required', 'proof_field' => 'required']);
        $admin = $this->memberOf($organisation, 'admin');
        $order = $this->makeOrder($organisation);
        $data = ['reference' => $order->reference, 'kind' => PaymentMethod::KIND_UPI, 'amount' => $order->total];
        $json = ['Accept' => 'application/json'];

        // Required for payers: required here too. A date to come is refused.
        $this->actingAs($admin)->postJson('/payment/payments/mark-paid', $data)->assertStatus(422)->assertJsonValidationErrors(['utr', 'proof']);
        $this->actingAs($admin)->postJson('/payment/payments/mark-paid', $data + ['paid_on' => now()->addDays(2)->toDateString()])->assertStatus(422)->assertJsonValidationErrors('paid_on');
        $this->assertSame(0, Payment::query()->count());

        $day = now()->subDays(2)->toDateString();
        $this->actingAs($admin)->post('/payment/payments/mark-paid', $data + ['utr' => '4123 4567 8901', 'paid_on' => $day, 'proof' => UploadedFile::fake()->image('paid.png')], $json)->assertCreated();
        $payment = Payment::query()->sole();
        $this->assertSame([Payment::STATUS_VERIFIED, '412345678901', 'paid.png', $day], [$payment->status, $payment->utr, $payment->proof_name, $payment->paid_on->toDateString()]);
        Storage::disk('local')->assertExists($payment->proof_path);
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->actingAs($admin)->get('/payment/payments/'.$payment->uid.'/proof')->assertOk();

        // Both optional: saved without them.
        $upi->update(['utr_field' => 'optional', 'proof_field' => 'optional']);
        $second = $this->makeOrder($organisation);
        $this->actingAs($admin)->postJson('/payment/payments/mark-paid', ['reference' => $second->reference] + $data)->assertCreated();
        $this->assertSame(Order::STATUS_PAID, $second->fresh()->status);
    }

    public function test_the_record_page_has_the_order_filled_in_and_goes_back(): void
    {
        $organisation = $this->makeOrganisation();
        $this->upi($organisation)->update(['utr_field' => 'optional', 'proof_field' => 'required']);
        $admin = $this->memberOf($organisation, 'admin');
        $buyer = $this->memberOf($organisation);
        $order = $this->makeOrder($organisation, $buyer);
        $page = '/payment/orders/'.$order->uid.'/record?return='.urlencode('/events/manage/registrations/x');

        // Not the buyer, nor another organisation's admin.
        $this->actingAs($buyer)->get($page)->assertNotFound();
        $this->actingAs($this->memberOf($this->makeOrganisation('Other'), 'admin'))->get($page)->assertNotFound();

        $slug = PaymentForms::MARK_PAID.'-'.strtolower($organisation->uid);
        $view = $this->actingAs($admin)->get($page)->assertOk()->assertSee($slug)->assertSee($order->reference);
        $this->assertSame([$order->reference, PaymentMethod::KIND_UPI], [$view->viewData('formData')['reference'], $view->viewData('formData')['kind']]);
        $fields = collect(json_decode(\Illuminate\Support\Facades\DB::table('form_schemas')->where('slug', $slug)->value('schema'), true)['fields'])->keyBy('id');
        $this->assertSame([true, false, true], [$fields['reference']['readonly'], $fields['utr']['required'], $fields['proof']['required']]);

        $data = ['kind' => PaymentMethod::KIND_CASH, 'amount' => $order->total];
        $save = '/payment/orders/'.$order->uid.'/record';
        $this->actingAs($buyer)->postJson($save, $data)->assertNotFound();
        $this->actingAs($admin)->from(url($page))->postJson($save, $data)
            ->assertCreated()->assertJsonPath('redirect_url', '/events/manage/registrations/x');
        // Paid: nothing to record any more; never to another site.
        $this->actingAs($admin)->get($page)->assertRedirect('/events/manage/registrations/x');
        foreach (['//evil.test', "/\t/evil.test", "/\n/evil.test", '/\\evil.test', 'https://evil.test'] as $elsewhere) {
            $this->actingAs($admin)->get('/payment/orders/'.$order->uid.'/record?return='.urlencode($elsewhere))->assertOk()->assertDontSee('evil.test')->assertViewHas('returnUrl', null);
        }
    }

    public function test_without_a_way_back_the_record_page_says_the_order_is_paid(): void
    {
        $organisation = $this->makeOrganisation();
        $admin = $this->memberOf($organisation, 'admin');
        $order = $this->makeOrder($organisation);
        $page = '/payment/orders/'.$order->uid.'/record';

        $next = $this->actingAs($admin)->from(url($page))
            ->postJson($page, ['kind' => PaymentMethod::KIND_CASH, 'amount' => $order->total])
            ->assertCreated()->json('redirect_url');
        $this->actingAs($admin)->get($next)->assertOk()->assertSee($order->fresh()->statusLabel())->assertDontSee(PaymentForms::MARK_PAID);
    }

    public function test_the_same_reference_in_two_organisations_never_pays_the_wrong_order(): void
    {
        $first = $this->makeOrganisation('First');
        $second = $this->makeOrganisation('Second');
        $super = $this->makeUser('super-admin');
        [$a, $b] = [$this->makeOrder($first), $this->makeOrder($second)];
        $this->assertSame($a->reference, $b->reference);
        $data = ['kind' => PaymentMethod::KIND_CASH, 'amount' => $b->total];

        // By reference with every organisation: refused, nothing paid.
        $this->actingAs($super)->postJson('/payment/payments/mark-paid', ['reference' => $b->reference] + $data)->assertStatus(422)->assertJsonValidationErrors('reference');
        $this->assertSame(0, Payment::query()->count());

        // The order's own form: that order, even if a reference is sent along.
        $this->actingAs($super)->postJson('/payment/orders/'.$b->uid.'/record', ['reference' => $a->reference] + $data)->assertCreated();
        $this->assertSame([Order::STATUS_AWAITING_PAYMENT, Order::STATUS_PAID], [$a->fresh()->status, $b->fresh()->status]);
        $this->assertSame((int) $second->id, (int) Payment::query()->sole()->organisation_id);
    }

    public function test_who_may_manage_one_order_can_record_its_payment(): void
    {
        $organisation = $this->makeOrganisation();
        $helper = $this->memberOf($organisation);
        $order = $this->makeOrder($organisation);
        \Iquesters\Payment\Support\PaymentAccess::allow(fn ($user, Order $o): bool => $user->id === $helper->id && $o->is($order));
        try {
            $this->actingAs($helper)->get('/payment/orders/'.$order->uid.'/record')->assertOk();
            // Cash: a UTR sent along is left out.
            $this->actingAs($helper)->postJson('/payment/orders/'.$order->uid.'/record', ['kind' => 'cash', 'amount' => $order->total, 'utr' => '412345678901'])->assertCreated();
        } finally {
            \Iquesters\Payment\Support\PaymentAccess::forget();
        }
        $this->assertSame([Order::STATUS_PAID, null], [$order->fresh()->status, Payment::query()->sole()->utr]);
    }

    public function test_today_is_the_admin_s_own_day(): void
    {
        // 25 December, 1 AM in India; still the 24th in UTC.
        $this->travelTo(Carbon::parse('2026-12-24 19:30:00', 'UTC'));
        $organisation = $this->makeOrganisation();
        $admin = $this->memberOf($organisation, 'admin');
        $order = $this->makeOrder($organisation);
        $page = '/payment/orders/'.$order->uid.'/record';
        $as = fn () => $this->actingAs($admin)->withCredentials()->withUnencryptedCookie('iq_tz', 'Asia/Kolkata');

        $this->assertSame('2026-12-25', $as()->get($page)->assertOk()->viewData('formData')['paid_on']);
        $data = ['kind' => 'cash', 'amount' => $order->total];
        $as()->postJson($page, $data + ['paid_on' => '2026-12-26'])->assertStatus(422)->assertJsonValidationErrors('paid_on');
        $as()->postJson($page, $data + ['paid_on' => '2026-12-25'])->assertCreated();
        $this->assertSame('2026-12-25', Payment::query()->sole()->paid_on->toDateString());
        // The stored form has no last day of its own (it would stay at the day it was seeded).
        $this->assertArrayNotHasKey('max', collect(PaymentForms::markPaid()['fields'])->firstWhere('id', 'paid_on'));
    }

    public function test_admins_only_see_their_own_organisations(): void
    {
        $ttv = $this->makeOrganisation();
        $other = $this->makeOrganisation('Other school');
        $this->upi($ttv);
        $buyer = $this->memberOf($ttv);
        $order = $this->makeOrder($ttv, $buyer);
        $this->sendProof($order, $buyer);
        $payment = Payment::query()->sole();

        $otherAdmin = $this->memberOf($other, 'admin');
        $this->assertSame([], $this->actingAs($otherAdmin)->getJson('/payment/payments/data')->assertOk()->json('response_schema.data'));
        $this->actingAs($otherAdmin)->postJson('/payment/payments/'.$payment->uid.'/decision', ['decision' => 'verify'])->assertNotFound();
        $this->actingAs($otherAdmin)->get('/payment/payments/'.$payment->uid.'/proof')->assertNotFound();
        $this->actingAs($otherAdmin)->postJson('/payment/payments/mark-paid', ['reference' => 'TTV-MEET-0001', 'kind' => 'cash', 'amount' => 600])->assertStatus(422);

        // Members don't reach the admin pages at all.
        $this->actingAs($buyer)->getJson('/payment/payments/data')->assertForbidden();

        // Another module may let more people manage (e.g. an event admin).
        $eventAdmin = $this->memberOf($ttv);
        PaymentAccess::allow(fn ($user, Order $o) => $user->is($eventAdmin) && $o->is($order));
        $this->assertTrue(PaymentAccess::canManage($eventAdmin, $order));
    }

    public function test_an_org_admin_sets_up_upi_and_the_refund_policy(): void
    {
        $organisation = $this->makeOrganisation();
        $admin = $this->memberOf($organisation, 'admin');

        $this->actingAs($admin)->get('/payment/settings')->assertOk()->assertSee('Payment settings of');
        $this->actingAs($admin)->followingRedirects()->get('/payment/settings/'.$organisation->uid)->assertOk();

        $this->actingAs($admin)->putJson('/payment/settings/'.$organisation->uid, ['upi_enabled' => true, 'upi_id' => 'not a upi id', 'payee_name' => 'TTV'])
            ->assertStatus(422)->assertJsonValidationErrors('upi_id');
        $this->actingAs($admin)->putJson('/payment/settings/'.$organisation->uid, [
            'upi_enabled' => true, 'upi_id' => 'ttv.alumni@okaxis', 'payee_name' => 'TTV Alumni', 'cash_enabled' => true, 'refund_policy' => 'No refunds after 25 Dec.',
        ])->assertOk();

        $upi = PaymentMethod::upiFor($organisation->id);
        $this->assertSame(['ttv.alumni@okaxis', 'TTV Alumni'], [$upi->setting('upi_id'), $upi->setting('payee_name')]);
        $this->assertSame('No refunds after 25 Dec.', $organisation->fresh()->getMetaValue('refund_policy'));

        $this->actingAs($this->memberOf($this->makeOrganisation('Other'), 'admin'))->get('/payment/settings/'.$organisation->uid)->assertNotFound();
    }

    public function test_the_page_follows_the_organisation_chosen_in_the_header(): void
    {
        [$a, $b] = [$this->makeOrganisation('First Club'), $this->makeOrganisation('Second Club')];
        $admin = $this->memberOf($a, 'admin');
        \Iquesters\Organisation\Support\OrganisationRoles::join($admin, $b, 'org-admin');
        $this->actingAs($admin);

        // None chosen: it asks, instead of opening the first one.
        $this->get('/payment/settings')->assertOk()->assertSee('Choose an organisation first')->assertDontSee('Payment settings of');
        // A link with the organisation in it chooses it; the page has no list of its own.
        $this->get('/payment/settings/'.$b->uid)->assertRedirect('/payment/settings');
        $this->assertSame($b->uid, session(\Iquesters\Organisation\Support\OrganisationContext::SESSION_KEY));
        $this->get('/payment/settings')->assertOk()->assertSee('Payment settings of Second Club')->assertDontSee('aria-label="Organisation"', false);
    }
}
