<?php

namespace Iquesters\Payment\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\Rule;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Commerce\Support\OrderException;
use Iquesters\Foundation\Rules\MobileNumber;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\PersonGender;
use Iquesters\Foundation\Support\PersonName;
use Iquesters\Foundation\Support\PersonPhone;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Models\Organisation;

/**
 * Giving to an organisation, for the website's /donate/{uid} and the apps' API alike: the
 * form's prefill, its rules, and the order (made, or changed before going on to pay).
 */
class DonationOrders
{
    use Loggable;

    public function __construct(private OrderService $orders) {}

    /** The form filled in: from the order when changing it, else from the account (a link may preset the amount). */
    public static function prefill(Product $product, ?Authenticatable $user, ?Order $order = null, string $preset = ''): array
    {
        $line = $order?->lines->first();
        $meta = (array) ($line?->meta ?? []);
        // The order's mobile when changing it; else theirs only when verified or saved by them in Settings.
        [$code, $number] = $order?->buyer_phone
            ? Phone::split($order->buyer_phone)
            : (PersonPhone::real($user) ?? [Phone::defaultCode(), '']);
        $preset = $order ? Donations::key((float) $order->total) : $preset;
        $suggested = in_array($preset, Donations::choices($product), true);

        return array_filter([
            // The order's name when changing it; else their name only when it's a real one (not guessed at sign-up).
            'name' => $order?->buyer_name ?? PersonName::real($user) ?? '',
            'email' => $user->email ?? '',
            'phone_code' => $code,
            'phone' => $number,
            'donation_choice' => $suggested ? $preset : ($order && Donations::choices($product) ? 'other' : null),
            'amount' => $order && ! $suggested ? (float) $order->total : null,
            'gender' => Donations::genderKey($meta['gender'] ?? null),
            'address' => $meta['address'] ?? null,
            'order' => $order?->uid,
        ], fn ($v) => $v !== null)
            // A new donation: the gender they saved in their profile, or the box to save it.
            + ($order ? [] : PersonGender::values($user, array_keys(Donations::genders())));
    }

    public static function rules(Product $product): array
    {
        $limits = $product->amountLimits();
        $choices = Donations::choices($product);

        return [
            'donation_choice' => $choices ? ['required', Rule::in($choices)] : ['nullable'],
            'amount' => [
                ...($choices ? ['exclude_unless:donation_choice,other', 'required'] : ['required']),
                'numeric', 'min:'.$limits['min'], 'max:'.($limits['max'] ?? 10000000),
            ],
            'name' => ['required', 'string', 'max:255'],
            'phone_code' => ['nullable', Rule::in(Phone::codes())],
            'phone' => ['required', 'string', 'max:25', new MobileNumber('phone_code')],
            'gender' => ['nullable', Rule::in(array_keys(Donations::genders()))],
            PersonGender::SAVE => ['nullable', 'boolean'],
            'address' => ['nullable', 'string', 'max:500'],
        ];
    }

    public static function messages(Product $product): array
    {
        return [
            'donation_choice.required' => 'Choose an amount.',
            'donation_choice.in' => 'Choose one of the amounts or "Other amount".',
            'amount.required' => 'Enter the amount you would like to give.',
            'amount.min' => 'A donation is '.$product->amountLimitsText().'.',
            'amount.max' => 'A donation is '.$product->amountLimitsText().'.',
        ];
    }

    /** Their own donation order of this organisation that may still change (not gone on to pay), or null. */
    public static function changeable(Authenticatable $user, Organisation $organisation, string $orderUid): ?Order
    {
        $order = Order::query()->with('lines')
            ->where('uid', $orderUid)
            ->where('organisation_id', $organisation->id)
            ->where('source', Donations::SOURCE)
            ->where('user_id', (int) $user->getAuthIdentifier())
            ->first();

        return $order && $order->isChangeable() ? $order : null;
    }

    /**
     * The donation order: a new one, or $changing with the new amount (its number and pay link stay).
     *
     * @param  array  $data  validated by rules()
     * @return array{order: Order, message: string}
     *
     * @throws OrderException
     */
    public function place(Organisation $organisation, Product $product, Authenticatable $user, array $data, ?Order $changing = null): array
    {
        $amount = Donations::amount($product, $data);
        $phone = Phone::format($data['phone_code'] ?? Phone::defaultCode(), $data['phone']) ?? trim(($data['phone_code'] ?? Phone::defaultCode()).' '.$data['phone']);
        $item = [
            'product' => (int) $product->id,
            'amount' => $amount,
            'meta' => array_filter([
                'donor' => trim($data['name']),
                'user_id' => (int) $user->getAuthIdentifier(),
                'email' => $user->email,
                'phone' => $phone,
                'gender' => isset($data['gender']) ? MasterList::label(PersonGender::LIST, $data['gender']) : null,
                'address' => isset($data['address']) ? trim($data['address']) : null,
            ], fn ($v) => $v !== null && $v !== ''),
        ];

        if ($changing) {
            $order = $this->orders->change($changing, [$item], ['by' => (int) $user->getAuthIdentifier(), 'note' => 'Donation changed by the donor.']);
            $order->forceFill(['buyer_name' => trim($data['name']), 'buyer_phone' => $phone])->save();
            Hook::fire('payment.donation.placed', $order, ['changed' => true]);
            static::logInfo('Donation changed', ['organisation' => $organisation->uid, 'order' => $order->uid, 'amount' => $amount]);

            return ['order' => $order, 'message' => 'Saved: your donation is now '.$product->formatAmount($amount).'.'];
        }

        $order = $this->orders->create($organisation, [
            'user_id' => (int) $user->getAuthIdentifier(),
            'name' => trim($data['name']),
            // The account's email (verified), not one typed in.
            'email' => $user->email,
            'phone' => $phone,
        ], [$item], [
            'source' => Donations::SOURCE,
            'ref_type' => Donations::SOURCE,
            'notes' => 'Donation to '.$organisation->name,
            'by' => (int) $user->getAuthIdentifier(),
        ]);
        PersonGender::saveFrom($user, $data);
        // The amount and the pay link by email (like a registration's "please pay").
        Hook::fire('payment.donation.placed', $order, ['changed' => false]);
        static::logInfo('Donation order made', ['organisation' => $organisation->uid, 'order' => $order->uid, 'amount' => $amount]);

        return ['order' => $order, 'message' => 'Thank you! Now pay '.$product->formatAmount($amount).' by UPI.'];
    }
}
