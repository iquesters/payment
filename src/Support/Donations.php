<?php

namespace Iquesters\Payment\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Schema;
use Iquesters\Commerce\Models\Product;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\PersonGender;
use Iquesters\Organisation\Models\Organisation;

/**
 * Giving to an organisation on its own (its public page's "Donate"): the
 * organisation's donation product (made in commerce, with its limits and
 * suggested amounts), the donor signed in with a verified email or phone
 * (a record of who gave), then a commerce order and the pay page.
 */
class Donations
{
    /** Orders made here: their source and ref_type. */
    public const SOURCE = 'donation';

    /** @deprecated Genders are master data now: genders() (foundation's list "gender"). */
    public const GENDERS = ['male' => 'Male', 'female' => 'Female', 'other' => 'Other', 'not_said' => 'Prefer not to say'];

    /** The genders offered now, in the admin's order (master data, foundation MasterList). @return array<string, string> */
    public static function genders(): array
    {
        return MasterList::choices(PersonGender::LIST);
    }

    /** The key of a gender kept in words on an order (also words since renamed: the first ones). */
    public static function genderKey(?string $words): ?string
    {
        if ($words === null || $words === '') {
            return null;
        }
        $key = array_search($words, self::genders(), true);

        return $key !== false ? (string) $key : ((string) array_search($words, PersonGender::OPTIONS, true) ?: null);
    }

    /** The word for giving (setting donation_label: "Donate", "Contribute"…): the button, the page title, "{word} to {organisation}". */
    public static function label(): string
    {
        try {
            $label = trim((string) \Iquesters\Foundation\Support\ConfProvider::from(\Iquesters\Payment\Enums\Module::PAYMENT)->donation_label);
        } catch (\Throwable $e) {
            $label = '';
        }

        return $label !== '' ? $label : 'Donate';
    }

    /** The form's heading: "Contribute to TTV Alumni Association". */
    public static function heading(Organisation $organisation): string
    {
        return self::label().' to '.$organisation->name;
    }

    /** The organisation's donation product on sale (public, active), if any. */
    public static function product(Organisation $organisation): ?Product
    {
        return Product::query()
            ->where('organisation_id', $organisation->id)
            ->where('type', 'donation')
            ->where('status', Product::STATUS_ACTIVE)
            ->where('visibility', Product::VISIBILITY_PUBLIC)
            ->where('custom_amount', true)
            ->orderBy('id')
            ->get()
            ->first(fn (Product $p) => $p->isOnSale());
    }

    /**
     * Whether the donor has proved one way to reach them (their email, or their
     * phone where the app records it), so a donation is never anonymous.
     */
    public static function verified(?Authenticatable $user): bool
    {
        if (! $user) {
            return false;
        }
        if (! empty($user->email_verified_at)) {
            return true;
        }

        return Schema::hasColumn('users', 'phone_verified_at') && ! empty($user->phone_verified_at);
    }

    /**
     * The amount choices on the form: the product's suggested amounts (as "1000"),
     * then "other". Empty when it suggests none (just the amount box).
     *
     * @return array<int, string>
     */
    public static function choices(Product $product): array
    {
        $amounts = $product->suggestedAmounts();

        return $amounts ? [...array_map(fn (float $a) => self::key($a), $amounts), 'other'] : [];
    }

    /** What is given: the suggested amount picked, else the amount typed. */
    public static function amount(Product $product, array $data): float
    {
        $choice = (string) ($data['donation_choice'] ?? '');
        if (self::choices($product) !== [] && $choice !== 'other' && $choice !== '') {
            return in_array($choice, self::choices($product), true) ? round((float) $choice, 2) : 0.0;
        }

        return max(0, round((float) ($data['amount'] ?? 0), 2));
    }

    /** An amount as a choice's value: "1000", "1250.5". */
    public static function key(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
    }
}
