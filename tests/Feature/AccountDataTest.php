<?php

namespace Iquesters\Payment\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Tests\TestCase;

/** Payments' part in deleting an account and in merging two (foundation AccountLifecycle). */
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

    private function paymentWithScreenshot($organisation, $user, string $path): Payment
    {
        Storage::disk('local')->put($path, 'screenshot');

        return Payment::create([
            'organisation_id' => $organisation->id, 'order_id' => $this->makeOrder($organisation, $user)->id, 'kind' => 'upi', 'amount' => 600, 'currency' => 'INR',
            'utr' => 'UTR'.$user->id.'000', 'status' => 'verified', 'submitted_by' => $user->id,
            'proof_path' => $path, 'proof_name' => 'asha-upi.png', 'proof_mime' => 'image/png', 'proof_size' => 10,
        ]);
    }

    public function test_deleting_an_account_removes_its_screenshots_and_keeps_the_payments(): void
    {
        Storage::fake('local');
        $organisation = $this->makeOrganisation();
        $gone = $this->makeUser();
        $other = $this->makeUser();
        $payment = $this->paymentWithScreenshot($organisation, $gone, 'payment/proofs/a/one.png');
        $kept = $this->paymentWithScreenshot($organisation, $other, 'payment/proofs/b/two.png');

        AccountLifecycle::erase($gone->id);

        $payment->refresh();
        foreach (['proof_path', 'proof_name', 'proof_mime', 'proof_size'] as $column) {
            $this->assertNull($payment->{$column}, $column);
        }
        $this->assertSame(['600.00', 'UTR'.$gone->id.'000', 'verified'], [$payment->amount, $payment->utr, $payment->status]);
        Storage::disk('local')->assertMissing('payment/proofs/a/one.png');
        // Someone else's payment isn't touched.
        $this->assertSame('payment/proofs/b/two.png', $kept->fresh()->proof_path);
        Storage::disk('local')->assertExists('payment/proofs/b/two.png');
    }

    public function test_a_screenshot_an_admin_recorded_goes_with_the_buyer_not_the_admin(): void
    {
        Storage::fake('local');
        $organisation = $this->makeOrganisation();
        $admin = $this->memberOf($organisation, 'admin');
        $buyer = $this->makeUser();
        $order = $this->makeOrder($organisation, $buyer);
        // Through the order's own form, as the admin does it.
        $this->actingAs($admin)->post('/payment/orders/'.$order->uid.'/record', [
            'kind' => 'upi_manual', 'amount' => $order->total, 'utr' => '412345678901',
            'proof' => \Illuminate\Http\UploadedFile::fake()->create('upi.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $payment = Payment::query()->sole();
        $path = $payment->proof_path;
        $this->assertNotNull($path);

        AccountLifecycle::erase($admin->id);
        $this->assertSame($path, $payment->fresh()->proof_path);
        Storage::disk('local')->assertExists($path);

        AccountLifecycle::erase($buyer->id);
        $this->assertNull($payment->fresh()->proof_path);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_a_deletion_that_is_undone_keeps_the_screenshot(): void
    {
        Storage::fake('local');
        $user = $this->makeUser();
        $payment = $this->paymentWithScreenshot($this->makeOrganisation(), $user, 'payment/proofs/a/one.png');

        try {
            DB::transaction(function () use ($user) {
                AccountLifecycle::erase($user->id);
                throw new \RuntimeException('Another module failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame('payment/proofs/a/one.png', $payment->fresh()->proof_path);
        Storage::disk('local')->assertExists('payment/proofs/a/one.png');
    }

    public function test_what_someone_did_for_another_person_is_not_their_own_data(): void
    {
        // Download my data (foundation PersonalData) lists by "person": here the row belongs to its parent.
        $entities = (new \ReflectionClass(\Iquesters\Payment\Database\Seeders\PaymentSeeder::class))->getDefaultProperties()['entities'];

        $this->assertArrayNotHasKey('person', $entities['payments']);
        $this->assertSame('orders', $entities['payments']['parent'][0]);
        $this->assertSame('user_id', $entities['orders']['person'] ?? 'user_id');
    }
}
