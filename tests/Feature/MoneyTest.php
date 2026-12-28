<?php

namespace Iquesters\Payment\Tests\Feature;

use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Payment\Contracts\MoneyHold;
use Iquesters\Payment\Enums\Module;
use Iquesters\Payment\Models\LedgerEntry;
use Iquesters\Payment\Models\PaymentMethod;
use Iquesters\Payment\Models\PayoutAccount;
use Iquesters\Payment\Models\Withdrawal;
use Iquesters\Payment\Services\Ledger;
use Iquesters\Payment\Services\MoneyHolds;
use Iquesters\Payment\Services\Withdrawals;
use Iquesters\Payment\Support\Hold;
use Iquesters\Payment\Support\PaymentForms;
use Iquesters\Payment\Tests\Concerns\UsesRazorpay;
use Iquesters\Payment\Tests\TestCase;
use Iquesters\UserInterface\Support\LiveForms;

/** An organisation's online money: its balance, where it is sent, withdrawals, and the site's Razorpay settings. */
class MoneyTest extends TestCase
{
    use UsesRazorpay;

    private Organisation $club;

    protected function setUp(): void
    {
        parent::setUp();
        $this->razorpayOn();
        PaymentForms::syncAll();
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->takesOnline($this->club);
    }

    /** @return array the balance once ₹600 was paid online (₹585.84 after the fee) */
    private function collect(float $price = 600): array
    {
        $this->paidOnline($this->makeOrder($this->club, $this->makeUser(), $price));

        return app(Ledger::class)->balance($this->club->id);
    }

    private function balance(): array
    {
        return app(Ledger::class)->balance($this->club->id);
    }

    private function account(): PayoutAccount
    {
        $details = ['holder' => 'Alpha Club', 'account_number' => '123456789012', 'ifsc' => 'HDFC0001234'];

        return PayoutAccount::create(['organisation_id' => $this->club->id, 'kind' => 'bank', 'details' => $details, 'label' => PayoutAccount::labelOf('bank', $details)]);
    }

    public function test_money_waits_the_hold_days_before_it_can_be_withdrawn(): void
    {
        $money = $this->collect();
        $this->assertSame([600.0, 14.16, 585.84, 0.0, 585.84], [$money['collected'], $money['fees'], $money['balance'], $money['available'], $money['upcoming']]);

        $this->travel(4)->days();
        $money = app(Ledger::class)->balance($this->club->id);
        $this->assertSame([585.84, 0.0], [$money['available'], $money['upcoming']]);
    }

    public function test_another_module_holds_an_orders_money_until_what_it_was_for_is_over(): void
    {
        $over = now()->addDays(20)->startOfSecond();
        $rule = new class implements MoneyHold
        {
            public ?Hold $hold = null;

            public function holdFor(Order $order): ?Hold
            {
                return $this->hold;
            }
        };
        $this->app->instance('test.hold', $rule);
        $this->app->tag(['test.hold'], MoneyHold::TAG);

        // Nothing holds it: some days after the payment.
        $this->collect(100);
        // The second order is for something in 20 days.
        $rule->hold = Hold::until($over);
        $held = $this->makeOrder($this->club, $this->makeUser(), 600);
        $row = $this->paidOnline($held);

        $this->travel(4)->days();
        $this->assertSame([97.64, 585.84], [$this->balance()['available'], $this->balance()['upcoming']]);

        // A refund of the held order comes out of the held money.
        $this->webhook('refund.processed', ['refund' => ['id' => 'rfnd_1', 'payment_id' => $row->fresh()->gateway_payment_id, 'amount' => 10000]])->assertOk();
        $this->assertSame([97.64, 485.84], [$this->balance()['available'], $this->balance()['upcoming']]);

        // Called off: held with no end, also long after.
        $rule->hold = Hold::withNoEnd();
        app(MoneyHolds::class)->refresh([$held->id]);
        $this->travel(60)->days();
        $this->assertSame(97.64, $this->balance()['available']);
        $this->actingAs($this->memberOf($this->club, 'admin'))->getJson('/payment/money/'.$this->club->uid.'/data')->assertOk()->assertJsonFragment(['available' => 'On hold']);

        // On again, and over: ready.
        $rule->hold = Hold::until($over);
        app(MoneyHolds::class)->refresh([$held->id]);
        $this->assertSame(583.48, $this->balance()['available']);
    }

    public function test_changing_the_bank_details_pauses_withdrawals_and_tells_every_admin(): void
    {
        $this->collect();
        $this->travel(4)->days();
        $admin = $this->memberOf($this->club, 'admin');
        $url = '/payment/money/'.$this->club->uid;
        $upi = ['kind' => 'upi', 'holder' => 'Alpha Club', 'upi_id' => 'alpha@okaxis'];
        $this->actingAs($admin);

        // The first one pauses nothing; saving it again neither.
        $this->putJson($url.'/payout', $upi)->assertOk();
        $this->putJson($url.'/payout', $upi)->assertOk();
        $this->assertNull(PayoutAccount::for($this->club->id)->paused_until);
        $this->postJson($url.'/withdraw', ['amount' => 100])->assertOk();

        $this->putJson($url.'/payout', ['upi_id' => 'someone@okaxis'] + $upi)->assertOk();
        $account = PayoutAccount::for($this->club->id);
        $this->assertTrue($account->isPaused());
        $this->assertEqualsWithDelta(48 * 60, now()->diffInMinutes($account->paused_until), 1);
        $message = $this->postJson($url.'/withdraw', ['amount' => 100])->assertStatus(422)->json('message');
        $this->assertStringContainsString('The bank details changed', $message);
        $this->followingRedirects()->get($url)->assertOk()->assertSee('Paused');
        // The one asked for before goes where it said then; the operator is told.
        $open = Withdrawal::query()->sole();
        $this->assertSame('alpha@okaxis', ((array) $open->payout)['upi_id']);
        $this->actingAs($this->makeUser('super-admin'))->get('/payment/withdrawals/'.$open->uid.'/summary')->assertOk()->assertSee('changed its bank details');

        $this->travel(49)->hours();
        $this->actingAs($admin)->postJson($url.'/withdraw', ['amount' => 100])->assertOk();
    }

    public function test_a_withdrawal_is_asked_then_sent_by_hand(): void
    {
        $this->collect();
        $this->travel(4)->days();
        $admin = $this->memberOf($this->club, 'admin');
        $url = '/payment/money/'.$this->club->uid;
        $this->actingAs($admin);

        // Where to send it comes first.
        $this->postJson($url.'/withdraw', ['amount' => 500])->assertStatus(422)->assertJsonPath('errors.amount.0', 'First say where to send the money (bank account or UPI ID).');
        $this->putJson($url.'/payout', ['kind' => 'bank', 'holder' => 'Alpha Club', 'account_number' => '123456789012', 'account_number_again' => '123456789012', 'ifsc' => 'hdfc0001234'])->assertOk();

        // Too little, too much.
        $this->postJson($url.'/withdraw', ['amount' => 50])->assertStatus(422)->assertJsonPath('message', 'The smallest withdrawal is ₹100.');
        $this->postJson($url.'/withdraw', ['amount' => 585.85])->assertStatus(422)->assertJsonPath('message', 'You can withdraw up to ₹585.84 now.');
        $this->postJson($url.'/withdraw', ['amount' => 500, 'note' => 'For the hall'])->assertOk();

        // Set aside at once: the same money can't be asked for twice.
        $money = app(Ledger::class)->balance($this->club->id);
        $this->assertSame([85.84, 500.0], [$money['available'], $money['waiting']]);
        $this->postJson($url.'/withdraw', ['amount' => 500])->assertStatus(422);

        $withdrawal = Withdrawal::query()->sole();
        $this->assertSame('WD-0001', $withdrawal->reference);
        // The organisation's admin can't mark it sent.
        $this->postJson('/payment/withdrawals/'.$withdrawal->uid.'/decision', ['decision' => 'paid', 'transfer_reference' => 'X'])->assertForbidden();

        $this->actingAs($this->makeUser('super-admin'));
        $this->postJson('/payment/withdrawals/'.$withdrawal->uid.'/decision', ['decision' => 'paid'])->assertStatus(422)->assertJsonValidationErrors('transfer_reference');
        $this->postJson('/payment/withdrawals/'.$withdrawal->uid.'/decision', ['decision' => 'paid', 'transfer_reference' => 'HDFCN5202612110001'])->assertOk();
        $this->assertSame([Withdrawal::STATUS_PAID, 'HDFCN5202612110001'], [$withdrawal->fresh()->status, $withdrawal->fresh()->transfer_reference]);
        $money = app(Ledger::class)->balance($this->club->id);
        $this->assertSame([85.84, 0.0, 500.0], [$money['balance'], $money['waiting'], $money['withdrawn']]);
        // Decided once.
        $this->postJson('/payment/withdrawals/'.$withdrawal->uid.'/decision', ['decision' => 'reject', 'reason' => 'No'])->assertStatus(422);
        $this->assertSame(85.84, app(Ledger::class)->balance($this->club->id)['balance']);
    }

    public function test_a_refused_or_cancelled_withdrawal_gives_the_money_back_once(): void
    {
        $this->collect();
        $this->account();
        $this->travel(4)->days();
        $admin = $this->memberOf($this->club, 'admin');
        $service = app(Withdrawals::class);

        $first = $service->request($this->club, 300, $admin->id);
        $this->actingAs($this->makeUser('super-admin'))->postJson('/payment/withdrawals/'.$first->uid.'/decision', ['decision' => 'reject', 'reason' => 'The account name differs'])->assertOk();
        $this->assertSame(585.84, app(Ledger::class)->balance($this->club->id)['available']);

        $second = $service->request($this->club, 300, $admin->id);
        $this->actingAs($admin)->postJson('/payment/withdrawals/'.$second->uid.'/cancel')->assertOk();
        $this->postJson('/payment/withdrawals/'.$second->uid.'/cancel')->assertStatus(422);
        $this->assertSame(585.84, app(Ledger::class)->balance($this->club->id)['available']);
        $this->assertSame(2, LedgerEntry::query()->where('type', LedgerEntry::WITHDRAWAL_RETURNED)->count());
    }

    public function test_a_withdrawal_being_sent_can_no_longer_be_cancelled(): void
    {
        $this->collect();
        $this->account();
        $this->travel(4)->days();
        $admin = $this->memberOf($this->club, 'admin');
        $withdrawal = app(Withdrawals::class)->request($this->club, 500, $admin->id);
        $decide = '/payment/withdrawals/'.$withdrawal->uid.'/decision';

        // The operator starts sending it: the organisation can't take it back (and ask again).
        $this->actingAs($this->makeUser('super-admin'))->postJson($decide, ['decision' => 'sending'])->assertOk();
        $this->assertSame(Withdrawal::STATUS_SENDING, $withdrawal->fresh()->status);
        $this->actingAs($admin)->getJson('/payment/withdrawals/data/'.$withdrawal->uid)->assertOk()->assertJsonFragment(['can_cancel' => '0', 'status_label' => 'Being sent']);
        $this->postJson('/payment/withdrawals/'.$withdrawal->uid.'/cancel')->assertStatus(422)
            ->assertJsonPath('message', 'This withdrawal is being sent now, so it can no longer be cancelled.');
        $money = app(Ledger::class)->balance($this->club->id);
        $this->assertSame([85.84, 500.0], [$money['available'], $money['waiting']]);

        // Then sent (or refused, if the bank sends it back).
        $this->actingAs($this->makeUser('super-admin'))->postJson($decide, ['decision' => 'sending'])->assertStatus(422);
        $this->postJson($decide, ['decision' => 'paid', 'transfer_reference' => 'HDFCN5202612110002'])->assertOk();
        $this->assertSame(Withdrawal::STATUS_PAID, $withdrawal->fresh()->status);
        $this->assertSame(500.0, app(Ledger::class)->balance($this->club->id)['withdrawn']);
    }

    public function test_the_account_is_kept_secret(): void
    {
        $this->account();
        $this->collect();
        $this->travel(4)->days();
        $admin = $this->memberOf($this->club, 'admin');
        $withdrawal = app(Withdrawals::class)->request($this->club, 200, $admin->id);

        // Never readable in the database, nor sent back in a model.
        foreach (['payment_payout_accounts' => 'details', 'payment_withdrawals' => 'payout'] as $table => $column) {
            $this->assertStringNotContainsString('123456789012', (string) \DB::table($table)->value($column));
        }
        $this->assertStringNotContainsString('123456789012', $withdrawal->toJson());

        // The organisation sees the last digits; the one sending the money sees it all.
        $this->actingAs($admin)->followingRedirects()->get('/payment/money/'.$this->club->uid)->assertOk()->assertSee('••••9012')->assertDontSee('123456789012');
        $this->get('/payment/withdrawals/'.$withdrawal->uid.'/summary')->assertOk()->assertSee('••••9012')->assertDontSee('123456789012');
        $this->actingAs($this->makeUser('super-admin'))->get('/payment/withdrawals/'.$withdrawal->uid.'/summary')->assertOk()->assertSee('123456789012');
    }

    public function test_the_account_is_checked(): void
    {
        $this->actingAs($this->memberOf($this->club, 'admin'));
        $url = '/payment/money/'.$this->club->uid.'/payout';
        $bank = ['kind' => 'bank', 'holder' => 'Alpha Club', 'account_number' => '123456789012', 'account_number_again' => '123456789012', 'ifsc' => 'HDFC0001234'];
        $this->putJson($url, ['account_number_again' => '123456789013'] + $bank)->assertStatus(422)->assertJsonValidationErrors('account_number_again');
        $this->putJson($url, ['account_number' => '12-34', 'account_number_again' => '12-34'] + $bank)->assertStatus(422)->assertJsonValidationErrors('account_number');
        $this->putJson($url, ['ifsc' => 'HDFC'] + $bank)->assertStatus(422)->assertJsonValidationErrors('ifsc');
        $this->putJson($url, ['kind' => 'upi', 'holder' => 'Alpha', 'upi_id' => 'not a upi id'])->assertStatus(422)->assertJsonValidationErrors('upi_id');
        $this->putJson($url, ['kind' => 'upi', 'holder' => 'Alpha', 'upi_id' => 'Alpha.Club@okaxis'])->assertOk();
        $this->assertSame('••••ub@okaxis', PayoutAccount::for($this->club->id)->label);
    }

    public function test_each_organisation_sees_only_its_own_money(): void
    {
        $this->account();
        $this->collect();
        $this->travel(4)->days();
        $withdrawal = app(Withdrawals::class)->request($this->club, 200, $this->memberOf($this->club, 'admin')->id);
        $other = $this->makeOrganisation('Beta Club');

        // Its own member, another organisation's admin: not allowed.
        $member = $this->memberOf($this->club);
        $this->assertContains($this->actingAs($member)->get('/payment/money/'.$this->club->uid)->getStatusCode(), [403, 404]);
        $theirs = $this->memberOf($other, 'admin');
        $this->actingAs($theirs)->get('/payment/money/'.$this->club->uid)->assertNotFound();
        $this->getJson('/payment/money/'.$this->club->uid.'/data')->assertNotFound();
        $this->postJson('/payment/money/'.$this->club->uid.'/withdraw', ['amount' => 100])->assertNotFound();
        $this->getJson('/payment/withdrawals/data/'.$withdrawal->uid)->assertNotFound();
        $this->postJson('/payment/withdrawals/'.$withdrawal->uid.'/cancel')->assertNotFound();
        $this->assertSame([], $this->getJson('/payment/withdrawals/data')->assertOk()->json('response_schema.data'));
        $this->get('/payment/money')->assertOk()->assertSee($other->name.': you can withdraw');
    }

    public function test_the_money_page_and_its_lists(): void
    {
        $this->collect();
        $admin = $this->memberOf($this->club, 'admin');
        $this->actingAs($admin)->followingRedirects()->get('/payment/money/'.$this->club->uid)->assertOk()
            ->assertSee('Alpha Club')->assertSee('₹600')->assertSee('₹14.16')->assertSee('Add a bank account or UPI ID');

        $rows = $this->getJson('/payment/money/'.$this->club->uid.'/data')->assertOk()->json('response_schema.data');
        $this->assertSame([['Payment fee', '-₹14.16'], ['Payment received', '+₹600']], array_map(fn ($r) => [$r['what'], $r['amount_label']], $rows));
        $this->assertStringStartsWith('From ', $rows[0]['available']);

        $this->account();
        $this->travel(4)->days();
        app(Withdrawals::class)->request($this->club, 200, $admin->id);
        $row = $this->getJson('/payment/withdrawals/data?sort=-amount_label')->assertOk()->json('response_schema.data.0');
        $this->assertSame(['WD-0001', 'Alpha Club', '₹200', 'Waiting', '0', '1'], [$row['reference'], $row['organisation'], $row['amount_label'], $row['status_label'], $row['can_decide'], $row['can_cancel']]);
        $row = $this->actingAs($this->makeUser('super-admin'))->getJson('/payment/withdrawals/data')->assertOk()->json('response_schema.data.0');
        $this->assertSame('1', $row['can_decide']);
    }

    // ---- The site's Razorpay settings ---------------------------------------

    private function settings(array $changes = []): array
    {
        return $changes + [
            'razorpay_enabled' => true, 'razorpay_key_id' => 'rzp_test_NEW1', 'razorpay_key_secret' => '', 'razorpay_webhook_secret' => '',
            'gateway_fee_percent' => 2, 'platform_fee_percent' => 0, 'fee_gst_percent' => 18, 'fee_bearer' => 'organiser',
            'withdrawal_hold_days' => 3, 'withdrawal_min' => 100,
        ];
    }

    public function test_only_super_admins_set_razorpay_and_its_secrets_are_never_shown(): void
    {
        $this->actingAs($this->memberOf($this->club, 'admin'))->get('/payment/online')->assertForbidden();
        $this->putJson('/payment/online', $this->settings())->assertForbidden();

        $this->paymentConf(['razorpay_key_id' => 'rzp_test_ABC123']);
        $this->actingAs($this->makeUser('super-admin'));
        $this->get('/payment/online')->assertOk()->assertSee('rzp_test_ABC123')->assertSee('/payment/webhooks/razorpay')->assertSee('Test keys')
            ->assertDontSee($this->keySecret)->assertDontSee($this->hookSecret);
        // Nor readable in the database.
        $this->assertStringNotContainsString($this->keySecret, (string) json_encode(\DB::table('module_settings')->get()));

        // Left empty: the secrets stay.
        $this->putJson('/payment/online', $this->settings())->assertOk()->assertJsonPath('message', 'Saved: Razorpay is on.');
        $conf = ConfProvider::from(Module::PAYMENT);
        $this->assertSame(['rzp_test_NEW1', $this->keySecret, $this->hookSecret], [$conf->razorpay_key_id, $conf->razorpay_key_secret, $conf->razorpay_webhook_secret]);

        $this->putJson('/payment/online', $this->settings(['razorpay_key_id' => 'my-key']))->assertStatus(422)->assertJsonValidationErrors('razorpay_key_id');
        $this->putJson('/payment/online', $this->settings(['razorpay_enabled' => false]))->assertOk()->assertJsonPath('message', 'Saved: Razorpay is off.');
        $this->get('/payment/online')->assertOk()->assertDontSee('Test keys');
    }

    public function test_razorpay_needs_its_keys_to_be_turned_on(): void
    {
        $this->paymentConf(['razorpay_enabled' => false, 'razorpay_key_id' => '', 'razorpay_key_secret' => '', 'razorpay_webhook_secret' => '']);
        $this->actingAs($this->makeUser('super-admin'));
        $this->putJson('/payment/online', $this->settings(['razorpay_key_id' => '']))->assertStatus(422)
            ->assertJsonValidationErrors(['razorpay_key_id', 'razorpay_key_secret', 'razorpay_webhook_secret']);
        $this->putJson('/payment/online', $this->settings(['razorpay_key_secret' => 's1', 'razorpay_webhook_secret' => 's2']))->assertOk();
    }

    public function test_an_organisation_turns_online_payments_on_and_off(): void
    {
        $org = $this->makeOrganisation('Beta Club');
        $this->actingAs($this->memberOf($org, 'admin'));
        $url = '/payment/settings/'.$org->uid;
        $this->followingRedirects()->get($url)->assertOk();

        $this->putJson($url, ['online_enabled' => true, 'fee_bearer' => 'payer'])->assertOk();
        $method = PaymentMethod::onlineFor($org->id);
        $this->assertSame('payer', $method->setting('fee_bearer'));
        $this->putJson($url, ['online_enabled' => false])->assertOk();
        $this->assertNull(PaymentMethod::onlineFor($org->id));

        // The site has none: it can't be turned on.
        $this->paymentConf(['razorpay_enabled' => false]);
        $this->putJson($url, ['online_enabled' => true])->assertStatus(422)->assertJsonValidationErrors('online_enabled');
        $this->assertNull(PaymentMethod::onlineFor($org->id));
    }

    public function test_with_test_keys_only_a_super_admin_turns_online_payments_on(): void
    {
        $org = $this->makeOrganisation('Beta Club');
        $url = '/payment/settings/'.$org->uid;
        $admin = $this->memberOf($org, 'admin');
        $owner = $this->makeUser('super-admin');
        $this->paymentConf(['razorpay_key_id' => 'rzp_test_ABC123']);

        // Its own admin has no such field, and sending it anyway is refused; nothing else is saved then.
        $this->actingAs($admin)->followingRedirects()->get($url)->assertOk()->assertViewHas('formId', PaymentForms::SETTINGS_NOT_ONLINE);
        $this->putJson($url, ['online_enabled' => true, 'cash_enabled' => true])->assertStatus(422)->assertJsonValidationErrors('online_enabled');
        $this->assertSame(0, PaymentMethod::query()->where('organisation_id', $org->id)->count());

        // A super-admin turns it on, for this organisation only (Alpha Club had it).
        $this->actingAs($owner)->followingRedirects()->get($url)->assertOk()->assertViewHas('formId', PaymentForms::SETTINGS);
        $this->putJson($url, ['online_enabled' => true, 'fee_bearer' => 'payer'])->assertOk();
        $this->assertSame([$this->club->id, $org->id], PaymentMethod::query()->where('kind', PaymentMethod::KIND_RAZORPAY)->where('is_active', true)->orderBy('id')->pluck('organisation_id')->all());

        // Its admin saves a page opened before that, without the field: online payments stay as they were.
        $this->actingAs($admin)->putJson($url, ['upi_enabled' => true, 'upi_id' => 'club@okaxis', 'payee_name' => 'Beta Club'])->assertOk();
        $method = PaymentMethod::onlineFor($org->id);
        $this->assertSame(['payer', $owner->id], [$method->setting('fee_bearer'), (int) $method->updated_by]);
        // Now they see it: they can change who pays the fee, and turn it off, but not on again.
        $this->followingRedirects()->get($url)->assertOk()->assertViewHas('formId', PaymentForms::SETTINGS);
        $this->putJson($url, ['online_enabled' => true, 'fee_bearer' => 'organiser'])->assertOk();
        $this->assertSame('organiser', PaymentMethod::onlineFor($org->id)->setting('fee_bearer'));
        $this->putJson($url, ['online_enabled' => false])->assertOk();
        $this->assertNull(PaymentMethod::onlineFor($org->id));
        $this->followingRedirects()->get($url)->assertOk()->assertViewHas('formId', PaymentForms::SETTINGS_NOT_ONLINE);
        $this->putJson($url, ['online_enabled' => true])->assertStatus(422);
        $this->assertNull(PaymentMethod::onlineFor($org->id));

        // Real keys: its admin turns it on and off.
        $this->paymentConf(['razorpay_key_id' => 'rzp_live_ABC123']);
        $this->followingRedirects()->get($url)->assertOk()->assertViewHas('formId', PaymentForms::SETTINGS);
        $this->putJson($url, ['online_enabled' => true, 'fee_bearer' => 'payer'])->assertOk();
        // A page opened with the test keys, saved now: it had no such field, so nothing changes.
        $this->putJson($url, ['cash_enabled' => true])->assertOk();
        $this->assertSame('payer', PaymentMethod::onlineFor($org->id)?->setting('fee_bearer'));
        $this->putJson($url, ['online_enabled' => false])->assertOk();
        $this->assertNull(PaymentMethod::onlineFor($org->id));

        // Razorpay off: not shown to them.
        $this->paymentConf(['razorpay_enabled' => false]);
        $this->followingRedirects()->get($url)->assertOk()->assertViewHas('formId', PaymentForms::SETTINGS_NOT_ONLINE);
    }

    public function test_the_settings_form_without_online_payments_is_the_same_otherwise(): void
    {
        $ids = fn (object|array $form) => array_column(json_decode(json_encode($form), true)['fields'], 'id');
        $without = LiveForms::find(PaymentForms::SETTINGS_NOT_ONLINE);
        $this->assertSame(['online', 'online_enabled', 'fee_bearer'], array_values(array_diff($ids(PaymentForms::settings()), $ids($without))));
        $this->assertSame('/payment/settings/{uid}', $without->endpoint);
        $this->assertNull(LiveForms::find(PaymentForms::SETTINGS.'-other'));
    }

    public function test_the_page_follows_the_organisation_chosen_in_the_header(): void
    {
        [$a, $b] = [$this->makeOrganisation('First Club'), $this->makeOrganisation('Second Club')];
        $admin = $this->memberOf($a, 'admin');
        \Iquesters\Organisation\Support\OrganisationRoles::join($admin, $b, 'org-admin');
        $this->actingAs($admin);

        // None chosen: it asks, instead of opening the first one.
        $this->get('/payment/money')->assertOk()->assertSee('Choose an organisation first')->assertDontSee('you can withdraw');
        // A link with the organisation in it chooses it; the page has no list of its own.
        $this->get('/payment/money/'.$b->uid)->assertRedirect('/payment/money');
        $this->assertSame($b->uid, session(\Iquesters\Organisation\Support\OrganisationContext::SESSION_KEY));
        $this->get('/payment/money')->assertOk()->assertSee('Second Club: you can withdraw')->assertDontSee('aria-label="Organisation"', false);
    }
}
