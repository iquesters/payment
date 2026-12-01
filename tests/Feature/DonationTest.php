<?php

namespace Iquesters\Payment\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Organisation\Support\OrganisationProfile;
use Iquesters\Payment\Support\Donations;
use Iquesters\Payment\Support\PaymentForms;
use Iquesters\Payment\Tests\TestCase;

/** Donate on an organisation's public page: a verified donor, an order of its donation product, the pay page. */
class DonationTest extends TestCase
{
    private function donationProduct($organisation, array $attributes = []): Product
    {
        $product = Product::create($attributes + [
            'organisation_id' => $organisation->id, 'name' => 'Donation', 'type' => 'donation', 'kind' => 'virtual',
            'price' => 500, 'currency' => 'INR', 'custom_amount' => true, 'min_amount' => 500, 'max_amount' => 100000,
        ]);
        $product->setMetaValue(Product::META_DONATION_AMOUNTS, '500, 1000, 2000');
        $product->setMetaValue(Product::META_DONATION_HIGHLIGHT, '1000');
        $product->setMetaValue(Product::META_DONATION_MESSAGE, 'Your gift funds scholarships.');

        return $product;
    }

    private function verifiedUser()
    {
        $user = $this->makeUser();
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    private function give($organisation, $user, array $data = [])
    {
        return $this->actingAs($user)->postJson('/donate/'.$organisation->uid, $data + [
            'donation_choice' => '1000',
            'name' => 'Rahul Sen',
            'phone_code' => '+91',
            'phone' => '9800000001',
        ]);
    }

    public function test_a_verified_donor_gives_and_goes_to_the_pay_page(): void
    {
        $organisation = $this->makeOrganisation();
        $user = $this->verifiedUser();

        // No donation product: no page.
        $this->actingAs($user)->get('/donate/'.$organisation->uid)->assertNotFound();
        $this->donationProduct($organisation);

        // The form: the product's message and amounts as buttons, the account's email (read-only); an amount from the public page chosen.
        $this->actingAs($user)->get('/donate/'.$organisation->uid.'?amount=2000')->assertOk()
            ->assertSee('data-entity-uid="'.$organisation->uid.'"', false)
            ->assertViewHas('formData', fn ($data) => $data['donation_choice'] === '2000' && $data['email'] === $user->email);
        $fields = collect(json_decode(DB::table('form_schemas')->where('slug', PaymentForms::donationSlug($organisation))->value('schema'), true)['fields']);
        $this->assertSame('Your gift funds scholarships.', $fields->firstWhere('id', 'gift')['description']);
        $this->assertSame('Donate to '.$organisation->name, $fields->firstWhere('id', 'gift')['label']);
        $this->assertSame(['500', '1000', '2000', 'other'], array_column($fields->firstWhere('id', 'donation_choice')['options'], 'value'));
        $this->assertTrue($fields->firstWhere('id', 'email')['readonly']);

        // Not an offered amount; "Other" below the minimum; a bad mobile.
        $this->give($organisation, $user, ['donation_choice' => '700'])->assertStatus(422)->assertJsonValidationErrors('donation_choice');
        $this->give($organisation, $user, ['donation_choice' => 'other', 'amount' => 100])->assertStatus(422)->assertJsonPath('errors.amount.0', 'A donation is ₹500 to ₹100,000.');
        $this->give($organisation, $user, ['phone' => '12345'])->assertStatus(422)->assertJsonValidationErrors('phone');

        // Given: an order of the donation, with who gave (the account's email, not a typed one), then the pay page.
        $response = $this->give($organisation, $user, ['email' => 'someone@else.test', 'gender' => 'male', 'address' => 'Tribeni, Hooghly'])->assertOk();
        $order = Order::query()->where('source', Donations::SOURCE)->sole();
        $response->assertJsonPath('redirect_url', route('payment.pay', $order->uid));
        $this->assertSame(['1000.00', $user->email, 'Rahul Sen', '+91 98000 00001', Donations::SOURCE], [(string) $order->total, $order->buyer_email, $order->buyer_name, $order->buyer_phone, $order->ref_type]);
        $line = $order->lines()->sole();
        $this->assertSame(['Male', 'Tribeni, Hooghly'], [$line->meta['gender'], $line->meta['address']]);

        // "Other amount" within the limits.
        $this->give($organisation, $user, ['donation_choice' => 'other', 'amount' => 750])->assertOk();
        $this->assertSame('750.00', (string) Order::query()->where('source', Donations::SOURCE)->latest('id')->first()->total);
    }

    public function test_the_name_is_prefilled_only_when_it_is_a_real_one(): void
    {
        $organisation = $this->makeOrganisation();
        $this->donationProduct($organisation);

        // A real name (typed, or from Google): prefilled.
        $named = $this->verifiedUser();
        $named->forceFill(['name' => 'Rahul Sen'])->save();
        $this->actingAs($named)->get('/donate/'.$organisation->uid)->assertViewHas('formData', fn ($d) => ($d['name'] ?? '') === 'Rahul Sen');

        // Only the name guessed at sign-up from their email (pritam@… → "Pritam"): left for them to type.
        $guessed = $this->verifiedUser();
        $guessed->forceFill(['name' => 'Pritam', 'email' => 'pritam@iquesters.test'])->save();
        $this->actingAs($guessed)->get('/donate/'.$organisation->uid)->assertViewHas('formData', fn ($d) => ($d['name'] ?? '') === '');
    }

    public function test_the_donor_changes_the_amount_before_paying(): void
    {
        $organisation = $this->makeOrganisation();
        $this->donationProduct($organisation);
        $user = $this->verifiedUser();
        $this->give($organisation, $user, ['gender' => 'female', 'address' => 'Hooghly'])->assertOk();
        $order = Order::query()->where('source', Donations::SOURCE)->sole();

        // The pay page offers "Change donation", back to the form filled in (amount, gender, address, the order).
        $this->actingAs($user)->get('/pay/'.$order->uid)->assertOk()->assertSee('Change donation');
        $this->actingAs($user)->get('/donate/'.$organisation->uid.'?order='.$order->uid)->assertOk()
            ->assertSee($order->reference)
            ->assertViewHas('formData', fn ($d) => $d['donation_choice'] === '1000' && $d['gender'] === 'female' && $d['address'] === 'Hooghly' && $d['order'] === $order->uid);

        // Saved: the same order, the new amount.
        $this->give($organisation, $user, ['donation_choice' => 'other', 'amount' => 1500, 'order' => $order->uid])->assertOk()
            ->assertJsonPath('redirect_url', route('payment.pay', $order->uid));
        $this->assertSame(1, Order::query()->count());
        $this->assertSame('1500.00', (string) $order->fresh()->total);
        $this->actingAs($user)->get('/donate/'.$organisation->uid.'?order='.$order->uid)->assertOk()
            ->assertViewHas('formData', fn ($d) => $d['donation_choice'] === 'other' && (float) $d['amount'] === 1500.0);

        // Someone else's order: not found. Gone on to pay: no more changes.
        $this->give($organisation, $this->verifiedUser(), ['order' => $order->uid])->assertNotFound();
        app(\Iquesters\Commerce\Services\OrderService::class)->startPayment($order->fresh(), $user->id);
        $this->give($organisation, $user, ['order' => $order->uid])->assertStatus(409);
        $this->assertSame('1500.00', (string) $order->fresh()->total);

        // "Paid on" can't be a future date (the pay page prefills today).
        $paidOn = collect(\Iquesters\Payment\Support\PaymentForms::proof()['fields'])->firstWhere('id', 'paid_on');
        $this->assertSame(now()->toDateString(), $paidOn['max']);
    }

    public function test_an_unverified_donor_is_asked_to_verify_first(): void
    {
        $organisation = $this->makeOrganisation();
        $this->donationProduct($organisation);
        $user = $this->makeUser(); // email not verified

        $this->actingAs($user)->get('/donate/'.$organisation->uid)->assertOk()->assertSee('Please verify your email first');
        $this->give($organisation, $user)->assertStatus(422);
        $this->assertSame(0, Order::query()->count());

        // Signed out: to sign in first (then back here).
        auth()->logout();
        $this->getJson('/donate/'.$organisation->uid)->assertUnauthorized();
    }

    public function test_the_public_page_offers_the_donation(): void
    {
        $organisation = $this->makeOrganisation();
        $organisation->setMetaValue(OrganisationProfile::PUBLIC_PAGE, '1');

        // No donation product: nothing to give to.
        $this->get('/o/'.$organisation->uid)->assertOk()->assertDontSee('/donate/'.$organisation->uid, false);

        $this->donationProduct($organisation);
        $this->get('/o/'.$organisation->uid)->assertOk()
            ->assertSee('/donate/'.$organisation->uid, false)->assertSee('Sign in to give.')
            ->assertDontSee('Your gift funds scholarships.'); // the button only: no appeal section

        // Signed in: the button without the note.
        $this->actingAs($this->makeUser())->get('/o/'.$organisation->uid)->assertOk()
            ->assertSee('/donate/'.$organisation->uid, false)->assertDontSee('Sign in to give.');
    }

    public function test_the_word_for_giving_is_a_setting(): void
    {
        $organisation = $this->makeOrganisation();
        $organisation->setMetaValue(OrganisationProfile::PUBLIC_PAGE, '1');
        $this->donationProduct($organisation);
        \Iquesters\Foundation\Support\ConfProvider::from(\Iquesters\Payment\Enums\Module::PAYMENT)->update(['donation_label' => 'Contribute']);

        // The public page's button, the page title and the form's heading: "Contribute to {organisation}".
        $this->get('/o/'.$organisation->uid)->assertOk()->assertSee('</i>Contribute', false)->assertDontSee('</i>Donate', false);
        $this->actingAs($this->verifiedUser())->get('/donate/'.$organisation->uid)->assertOk()->assertSee('Contribute');
        $fields = collect(json_decode(DB::table('form_schemas')->where('slug', PaymentForms::donationSlug($organisation))->value('schema'), true)['fields']);
        $this->assertSame('Contribute to '.$organisation->name, $fields->firstWhere('id', 'gift')['label']);
    }
}
