<?php

namespace Iquesters\Payment\Tests\Feature;

use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Payment\Models\Payment;
use Iquesters\Payment\Models\PayoutAccount;
use Iquesters\Payment\Models\Withdrawal;
use Iquesters\Payment\Services\PaymentService;
use Iquesters\Payment\Services\PayoutAccounts;
use Iquesters\Payment\Services\Withdrawals;
use Iquesters\Payment\Tests\Concerns\UsesRazorpay;
use Iquesters\Payment\Tests\TestCase;

/** The hooks payment fires, and the messages it declares on them: who gets which, saying what. */
class MessagesTest extends TestCase
{
    use UsesRazorpay;

    private Organisation $club;

    /** @var list<array{0: string, 1: mixed, 2: array}> hook, subject, data */
    private array $fired = [];

    /** @var list<array{0: string, 1: array, 2: array}> message, person, values */
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->makeOrganisation('Alpha Club');
    }

    /** From now on someone hears the hooks, as iquesters/notifications does. */
    private function listen(): void
    {
        Hook::listen('*', function ($subject, array $data, string $hook) {
            $this->fired[] = [$hook, $subject, $data];
            foreach (Messages::on($hook) as $key => $message) {
                if ($message['when'] && ! $message['when']($subject, $data)) {
                    continue;
                }
                $to = $message['to']($subject, $data);
                foreach (array_is_list($to) ? $to : [$to] as $person) {
                    $this->messages[] = [$key, $person, $message['values']($subject, $data, $person)];
                }
            }
        });
    }

    /** @return list<array{0: string, 1: array, 2: array}> the messages since the last time */
    private function messages(): array
    {
        return tap($this->messages, fn () => $this->messages = []);
    }

    private function about(Order $order, string $name, string $amount, array $more): array
    {
        return ['name' => $name, 'organisation' => 'Alpha Club', 'reference' => $order->reference, 'amount' => $amount, 'for' => (string) $order->notes, 'pay_url' => route('payment.pay', $order->uid)] + $more;
    }

    public function test_the_buyer_hears_about_the_payment(): void
    {
        $payments = app(PaymentService::class);
        $buyer = $this->makeUser();
        // Nobody listens (iquesters/notifications isn't installed): everything works.
        $payments->submitProof($this->makeOrder($this->club, $buyer), $buyer->id, '412345678900', null);

        $this->listen();
        $order = $this->makeOrder($this->club, $buyer, 1200);
        $person = ['email' => $buyer->email, 'name' => $buyer->name, 'phone' => '9800000001', 'user_id' => $buyer->id];
        $about = fn (string $reason = '') => $this->about($order, $buyer->name, '₹1,200.00', ['reason' => $reason]);

        $first = $payments->submitProof($order, $buyer->id, '412345678901', null);
        $payments->reject($first, 'Not in the bank statement yet', $this->makeUser()->id);
        $second = $payments->submitProof($order->fresh(), $buyer->id, '412345678902', null);
        $payments->verify($second, $this->makeUser()->id);
        $this->assertSame(['payment.submitted', 'payment.rejected', 'payment.submitted', 'payment.verified'], array_column($this->fired, 0));
        $this->assertTrue($first->is($this->fired[1][1]) && $second->is($this->fired[3][1]));
        $this->assertSame([
            ['payment.under_review', $person, $about()],
            ['payment.rejected', $person, $about('Not in the bank statement yet')],
            ['payment.under_review', $person, $about()],
            ['payment.verified', $person, $about()],
        ], $this->messages());

        // Paid at the desk by someone without an account; paid online.
        $desk = $this->makeOrder($this->club);
        $payments->markPaid($desk, 'cash', 600, $this->makeUser()->id);
        $this->razorpayOn();
        $this->takesOnline($this->club);
        $this->paidOnline($online = $this->makeOrder($this->club, $buyer));
        $this->assertSame([
            ['payment.verified', ['email' => null, 'name' => 'Rahul Sen', 'phone' => '9800000001', 'user_id' => null], $this->about($desk, 'Rahul Sen', '₹600.00', ['reason' => ''])],
            ['payment.verified', $person, $this->about($online, $buyer->name, '₹600.00', ['reason' => ''])],
        ], $this->messages());
    }

    public function test_a_donor_is_asked_to_pay_and_thanked(): void
    {
        $product = Product::create(['organisation_id' => $this->club->id, 'name' => 'Donation', 'type' => 'donation', 'kind' => 'virtual',
            'price' => 500, 'currency' => 'INR', 'custom_amount' => true, 'min_amount' => 500, 'max_amount' => 100000]);
        $product->setMetaValue(Product::META_DONATION_AMOUNTS, '500, 1000, 2000');
        $donor = $this->makeUser();
        $donor->forceFill(['email_verified_at' => now()])->save();
        $give = fn (array $data) => $this->actingAs($donor)->postJson('/donate/'.$this->club->uid, $data + ['name' => 'Rahul Sen', 'phone_code' => '+91', 'phone' => '9800000001'])->assertOk();
        $this->listen();

        $give(['donation_choice' => '1000']);
        $order = Order::query()->sole();
        $give(['donation_choice' => '2000', 'order' => $order->uid]);
        app(PaymentService::class)->markPaid($order->fresh(), 'cash', 2000, $this->makeUser()->id);

        $person = ['email' => $donor->email, 'name' => 'Rahul Sen', 'phone' => $order->buyer_phone, 'user_id' => $donor->id];
        $this->assertSame([['payment.donation.placed', ['changed' => false]], ['payment.donation.placed', ['changed' => true]], ['payment.verified', []]],
            array_map(fn (array $fired) => [$fired[0], $fired[2]], $this->fired));
        $this->assertSame([
            ['payment.donation_due', $person, $this->about($order, 'Rahul Sen', '₹1,000.00', ['changed' => ''])],
            ['payment.donation_due', $person, $this->about($order, 'Rahul Sen', '₹2,000.00', ['changed' => 'Your donation is now updated. '])],
            ['payment.donation_received', $person, $this->about($order, 'Rahul Sen', '₹2,000.00', ['reason' => ''])],
        ], $this->messages());
    }

    public function test_admins_hear_about_the_bank_details_and_the_withdrawals(): void
    {
        $this->razorpayOn();
        $this->takesOnline($this->club);
        $this->paidOnline($this->makeOrder($this->club, $this->makeUser(), 1000));
        $this->travel(4)->days();
        [$one, $two] = [$this->memberOf($this->club, 'admin'), $this->memberOf($this->club, 'admin')];
        $this->memberOf($this->club);
        $operator = $this->makeUser('super-admin');
        $person = fn ($user) => ['email' => $user->email, 'name' => $user->name, 'user_id' => $user->id];
        $this->listen();

        // Every admin, and whoever changed it, also when that is a super-admin.
        $save = fn (string $upi) => app(PayoutAccounts::class)->save($this->club, 'upi', ['holder' => 'Alpha Club', 'upi_id' => $upi], $operator);
        $save('alpha@okaxis');
        $changed = fn ($user, string $upi, string $pause) => ['payment.payout_changed', $person($user), ['name' => $user->name, 'organisation' => 'Alpha Club',
            'account' => PayoutAccount::labelOf('upi', ['holder' => 'Alpha Club', 'upi_id' => $upi]), 'changed_by' => $operator->name, 'pause' => $pause, 'money_url' => route('payment.money.show', $this->club->uid)]];
        $this->assertSame(array_map(fn ($user) => $changed($user, 'alpha@okaxis', ''), [$one, $two, $operator]), $this->messages());
        $withdrawal = app(Withdrawals::class)->request($this->club, 300, $one->id);
        $refused = app(Withdrawals::class)->request($this->club, 100.5, $one->id);

        $account = $save('club@okaxis');
        $this->assertTrue($account->is($this->fired[3][1]) && $this->club->is($this->fired[3][2]['organisation']) && $operator->is($this->fired[3][2]['by']));
        $this->assertTrue($this->club->is(Messages::get('payment.payout_changed')['ref']($account, $this->fired[3][2])));
        app(Withdrawals::class)->paid($withdrawal, $operator->id, 'HDFC01');
        app(Withdrawals::class)->reject($refused, $operator->id, 'The account name differs');
        $this->assertSame(['payment.payout_account.changed', 'payment.withdrawal.asked', 'payment.withdrawal.asked', 'payment.payout_account.changed', 'payment.withdrawal.paid', 'payment.withdrawal.rejected'], array_column($this->fired, 0));

        $about = fn (Withdrawal $of, $user, string $amount, string $result) => ['name' => $user->name, 'organisation' => 'Alpha Club', 'reference' => $of->reference, 'amount' => $amount, 'result' => $result, 'money_url' => route('payment.money.index')];
        $pause = 'To keep your money safe, nothing can be withdrawn until '.LocalTime::show($account->paused_until, 'datetime').'.';
        $this->assertSame([
            ['payment.withdrawal_asked', $person($operator), $about($withdrawal, $operator, '₹300', 'is waiting')],
            ['payment.withdrawal_asked', $person($operator), $about($refused, $operator, '₹100.50', 'is waiting')],
            ...array_map(fn ($user) => $changed($user, 'club@okaxis', $pause), [$one, $two, $operator]),
            ['payment.withdrawal_handled', $person($one), $about($withdrawal, $one, '₹300', 'has been sent to '.$withdrawal->payout['label'].' (bank reference HDFC01)')],
            ['payment.withdrawal_handled', $person($one), $about($refused, $one, '₹100.50', 'was not approved: The account name differs')],
        ], $this->messages());

        // Nobody asked for it (their account is gone): nobody hears.
        $refused->forceFill(['requested_by' => null]);
        Hook::fire('payment.withdrawal.paid', $refused);
        $this->assertSame([], $this->messages());
    }

    public function test_the_messages_are_on_by_email_and_which_are_recommended(): void
    {
        $messages = array_filter(Messages::all(), fn (array $message) => $message['module'] === 'payment');

        $this->assertSame(['payment.under_review', 'payment.verified', 'payment.donation_due', 'payment.donation_received', 'payment.withdrawal_asked', 'payment.payout_changed', 'payment.withdrawal_handled', 'payment.rejected'], array_keys($messages));
        $this->assertSame([['email']], array_values(array_unique(array_column($messages, 'default'), SORT_REGULAR)));
        $recommended = fn (string $channel) => array_keys(array_filter($messages, fn (array $message) => in_array($channel, $message['recommended'], true)));
        $this->assertSame(['payment.verified', 'payment.rejected'], $recommended('whatsapp'));
        // By email: all but the one that only says their details arrived.
        $this->assertSame(['payment.under_review'], array_values(array_diff(array_keys($messages), $recommended('email'))));
        // Only by email: the ones to admins.
        $this->assertSame(['payment.withdrawal_asked', 'payment.payout_changed', 'payment.withdrawal_handled'], array_keys(array_filter($messages, fn (array $message) => $message['short'] === [])));
    }
}
