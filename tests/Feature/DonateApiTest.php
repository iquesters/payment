<?php

namespace Iquesters\Payment\Tests\Feature;

use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Foundation\Support\PersonGender;
use Iquesters\Payment\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

/** Giving from an app: /api/payment/v1/me/donate/{organisation uid}, the website's form and order. */
class DonateApiTest extends TestCase
{
    private const API = '/api/payment/v1/me/donate/';

    private function donationProduct($organisation): Product
    {
        $product = Product::create([
            'organisation_id' => $organisation->id, 'name' => 'Donation', 'type' => 'donation', 'kind' => 'virtual',
            'price' => 500, 'currency' => 'INR', 'custom_amount' => true, 'min_amount' => 500, 'max_amount' => 100000,
        ]);
        $product->setMetaValue(Product::META_DONATION_AMOUNTS, '500, 1000, 2000');

        return $product;
    }

    private function verifiedUser()
    {
        $user = $this->makeUser();
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    public function test_a_verified_donor_gives_from_the_app_and_changes_it_before_paying(): void
    {
        $organisation = $this->makeOrganisation();
        Sanctum::actingAs($user = $this->verifiedUser());

        $this->getJson(self::API.$organisation->uid)->assertNotFound();
        $this->donationProduct($organisation);

        $form = $this->getJson(self::API.$organisation->uid.'?amount=2000')->assertOk()
            ->assertJsonPath('response_schema.data.may_give', true)
            ->assertJsonPath('response_schema.data.values.donation_choice', '2000')
            ->assertJsonPath('response_schema.data.values.email', $user->email)
            ->json('response_schema.data.form.fields');
        $this->assertContains('donation_choice', array_column($form, 'id'));

        $this->postJson(self::API.$organisation->uid, ['donation_choice' => 'other', 'amount' => 10, 'name' => 'Rahul Sen', 'phone_code' => '+91', 'phone' => '9800000001'])
            ->assertStatus(422)->assertJsonValidationErrors('amount', 'response_schema.errors');

        $data = $this->postJson(self::API.$organisation->uid, ['donation_choice' => '1000', 'name' => 'Rahul Sen', 'phone_code' => '+91', 'phone' => '9800000001'])
            ->assertOk()->assertJsonPath('response_schema.data.total', 1000)->json('response_schema.data');
        $order = Order::query()->where('uid', $data['order_uid'])->firstOrFail();
        $this->assertSame($user->id, (int) $order->user_id);

        // Changed before going on to pay: the same order, the new amount; its values come back filled in.
        $this->getJson(self::API.$organisation->uid.'?order='.$order->uid)->assertJsonPath('response_schema.data.values.order', $order->uid);
        $this->postJson(self::API.$organisation->uid, ['order' => $order->uid, 'donation_choice' => '2000', 'name' => 'Rahul Sen', 'phone_code' => '+91', 'phone' => '9800000001'])
            ->assertOk()->assertJsonPath('response_schema.data.order_uid', $order->uid)->assertJsonPath('response_schema.data.total', 2000);
        $this->assertSame(1, Order::query()->count());

        // Gone on to pay (or not theirs): refused with the reason, never a new donation's form.
        app(\Iquesters\Commerce\Services\OrderService::class)->startPayment($order->fresh());
        $this->getJson(self::API.$organisation->uid.'?order='.$order->uid)->assertStatus(422)
            ->assertJsonPath('message', 'You have gone on to pay, so this donation can no longer be changed.');
    }

    /** Where user-management keeps it, as a list here. */
    private function genderStore(): \ArrayObject
    {
        $kept = new \ArrayObject;
        PersonGender::storedUsing(fn (object $u) => $kept[$u->id] ?? null, function (object $u, string $g) use ($kept) {
            $kept[$u->id] = $g;
        });
        $this->beforeApplicationDestroyed(fn () => PersonGender::storedUsing(null, null));

        return $kept;
    }

    public function test_their_gender_is_saved_when_ticked_and_filled_in_next_time(): void
    {
        $kept = $this->genderStore();
        $this->donationProduct($organisation = $this->makeOrganisation());
        Sanctum::actingAs($user = $this->verifiedUser());
        $gift = ['donation_choice' => '1000', 'name' => 'Rahul Sen', 'phone_code' => '+91', 'phone' => '9800000001', 'gender' => 'not_said'];

        $fields = $this->getJson(self::API.$organisation->uid)->assertOk()
            ->assertJsonPath('response_schema.data.values.ask_gender', true)->json('response_schema.data.form.fields');
        $this->assertContains('save_gender', array_column($fields, 'id'));

        $order = $this->postJson(self::API.$organisation->uid, $gift)->assertOk()->json('response_schema.data.order_uid');
        $this->assertCount(0, $kept, 'not ticked');
        // Changing the donation: as it was given, not asked.
        $this->getJson(self::API.$organisation->uid.'?order='.$order)->assertOk()
            ->assertJsonPath('response_schema.data.values.gender', 'not_said')
            ->assertJsonMissingPath('response_schema.data.values.ask_gender');

        $this->postJson(self::API.$organisation->uid, ['save_gender' => true] + $gift)->assertOk();
        $this->assertSame([$user->id => 'not_said'], $kept->getArrayCopy());
        $this->getJson(self::API.$organisation->uid)->assertOk()
            ->assertJsonPath('response_schema.data.values.gender', 'not_said')
            ->assertJsonMissingPath('response_schema.data.values.ask_gender');
    }

    public function test_genders_come_from_master_data_and_a_renamed_one_still_fills_in(): void
    {
        $this->donationProduct($organisation = $this->makeOrganisation());
        Sanctum::actingAs($this->verifiedUser());
        \Iquesters\Foundation\Support\MasterList::seed(PersonGender::LIST);
        $gift = ['donation_choice' => '1000', 'name' => 'Rahul Sen', 'phone_code' => '+91', 'phone' => '9800000001', 'gender' => 'female'];
        $order = $this->postJson(self::API.$organisation->uid, $gift)->assertOk()->json('response_schema.data.order_uid');
        $this->assertSame('Female', Order::query()->where('uid', $order)->sole()->lines()->first()->meta['gender']);

        // An admin renames "Female" and hides "Other" (Master data).
        $parent = \Iquesters\Foundation\Models\MasterData::query()->where('key', PersonGender::LIST)->where('parent_id', 0)->value('id');
        \Iquesters\Foundation\Models\MasterData::query()->where('parent_id', $parent)->where('key', 'female')->update(['value' => 'Woman']);
        \Iquesters\Foundation\Models\MasterData::query()->where('parent_id', $parent)->where('key', 'other')->update(['status' => 'inactive']);
        \Iquesters\Foundation\Support\MasterList::forget();

        $data = $this->getJson(self::API.$organisation->uid.'?order='.$order)->assertOk()
            ->assertJsonPath('response_schema.data.values.gender', 'female')->json('response_schema.data');
        $options = collect($data['form']['fields'])->firstWhere('id', 'gender')['options'];
        $this->assertSame([['value' => 'male', 'label' => 'Male'], ['value' => 'female', 'label' => 'Woman'], ['value' => 'not_said', 'label' => 'Prefer not to say']], $options);
        $this->postJson(self::API.$organisation->uid, ['gender' => 'other'] + $gift)->assertStatus(422);
    }

    public function test_unverified_and_signed_out(): void
    {
        $organisation = $this->makeOrganisation();
        $this->donationProduct($organisation);

        $this->getJson(self::API.$organisation->uid)->assertUnauthorized();

        Sanctum::actingAs($this->makeUser());
        $this->getJson(self::API.$organisation->uid)->assertOk()->assertJsonPath('response_schema.data.may_give', false);
        $this->postJson(self::API.$organisation->uid, ['donation_choice' => '1000', 'name' => 'Rahul Sen', 'phone' => '9800000001'])->assertStatus(422);
        $this->assertSame(0, Order::query()->count());
    }
}
