<?php

namespace Iquesters\Payment\Support;

use Iquesters\Foundation\Support\Author;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Commerce\Models\Product;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\PersonGender;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Payment\Models\PaymentMethod;
use Iquesters\Payment\Models\PayoutAccount;
use Iquesters\Payment\Services\FeeCalculator;
use Iquesters\UserInterface\Support\LiveForms;

/** The payment module's form schemas (payment:seed rebuilds them). */
class PaymentForms
{
    public const PROOF = 'payment-proof';

    /** "Continue to payment": from then on the order can't change ({uid} = the order). */
    public const START = 'payment-start';

    public const DECISION = 'payment-decision';

    public const MARK_PAID = 'payment-mark-paid';

    public const SETTINGS = 'payment-settings';

    /** The same without online payments, for who may not switch them (PaymentAccess::maySwitchOnline). Built when opened. */
    public const SETTINGS_NOT_ONLINE = 'payment-settings-not-online';

    /** Super-admins: online payments (Razorpay) for the whole site. */
    public const ONLINE = 'payment-online';

    /** Where an organisation's withdrawals are sent ({uid} = the organisation). */
    public const PAYOUT = 'payment-payout';

    public const WITHDRAW = 'payment-withdraw';

    public const WITHDRAWAL_CANCEL = 'payment-withdrawal-cancel';

    /** Super-admins: a withdrawal sent or refused ({uid} = the withdrawal). */
    public const WITHDRAWAL_DECISION = 'payment-withdrawal-decision';

    /** The service provider: tell user-interface how the form that isn't saved is built. */
    public static function registerLive(): void
    {
        LiveForms::register(self::SETTINGS.'-', fn (string $which): ?array => self::SETTINGS.'-'.$which === self::SETTINGS_NOT_ONLINE ? self::settingsNotOnline() : null);
    }

    public static function syncAll(): void
    {
        self::upsert(self::PROOF, 'Payment details', self::proof());
        self::upsert(self::START, 'Continue to payment', self::start());
        self::upsert(self::DECISION, 'Verify a payment', self::decision());
        self::upsert(self::MARK_PAID, 'Record a payment', self::markPaid());
        self::upsert(self::SETTINGS, 'Payment settings', self::settings());
        self::upsert(self::ONLINE, 'Online payments', self::online());
        self::upsert(self::PAYOUT, 'Where to send the money', self::payout());
        self::upsert(self::WITHDRAW, 'Withdraw money', self::withdraw());
        self::upsert(self::WITHDRAWAL_CANCEL, 'Cancel a withdrawal', self::withdrawalCancel());
        self::upsert(self::WITHDRAWAL_DECISION, 'Pay a withdrawal', self::withdrawalDecision());
    }

    /** An organisation's payment-details form (its choices: UTR required / optional / not asked; screenshot required / optional). */
    public static function proofSlug(?string $organisationUid): string
    {
        return $organisationUid ? self::PROOF.'-'.strtolower($organisationUid) : self::PROOF;
    }

    /** Make (or bring up to date) an organisation's payment-details form. */
    public static function syncProof(Organisation $organisation): string
    {
        $slug = self::proofSlug($organisation->uid);
        self::upsert($slug, 'Payment details: '.$organisation->name, self::proof(ProofFields::for((int) $organisation->id)));

        return $slug;
    }

    /** An organisation's donation form: payment-donation-{organisation uid}. */
    public static function donationSlug(Organisation $organisation): string
    {
        return 'payment-donation-'.strtolower($organisation->uid);
    }

    /** Make (or bring up to date) an organisation's donation form, from its donation product. */
    public static function syncDonation(Organisation $organisation, Product $product): string
    {
        $slug = self::donationSlug($organisation);
        self::upsert($slug, Donations::label().': '.$organisation->name, self::donation($organisation, $product));

        return $slug;
    }

    /**
     * Giving to an organisation ({uid} = the organisation): the amount (the product's
     * suggested amounts as buttons, or "Other amount"), then who gives: name, the
     * account's email (verified), mobile, optional gender and address.
     */
    public static function donation(Organisation $organisation, Product $product): array
    {
        $limits = $product->amountLimits();
        $amount = ['id' => 'amount', 'type' => 'number', 'min' => $limits['min'], 'step' => '1', 'helperText' => $product->amountLimitsText().'.']
            + ($limits['max'] !== null ? ['max' => $limits['max']] : []);
        $fields = [
            ['id' => 'gift', 'type' => 'section', 'label' => Donations::heading($organisation),
                'description' => $product->donationMessage() ?? 'Every gift helps '.$organisation->name.'. Thank you for giving.'],
        ];
        if ($suggested = $product->suggestedAmounts()) {
            $highlight = $product->highlightedAmount();
            $options = array_map(fn (float $a) => ['value' => Donations::key($a), 'label' => $product->formatAmount($a)]
                + ($a === $highlight ? ['highlight' => true, 'badge' => 'Suggested'] : []), $suggested);
            $options[] = ['value' => 'other', 'label' => 'Other amount'];
            $fields[] = ['id' => 'donation_choice', 'label' => 'Choose an amount', 'type' => 'radio', 'display' => 'buttons', 'required' => true, 'options' => $options];
            $fields[] = $amount + ['label' => 'Your amount', 'placeholder' => 'Enter the amount', 'required' => true, 'showWhen' => ['field' => 'donation_choice', 'equals' => 'other']];
        } else {
            $fields[] = $amount + ['label' => 'Amount, ₹', 'placeholder' => 'Enter the amount', 'required' => true];
        }

        return [
            'endpoint' => '/donate/{uid}',
            'method' => 'POST',
            'submitButtonLabel' => 'Continue to pay',
            'submittingLabel' => 'Saving',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'disableSnackbar' => true,
            // Two short fields per row from tablets up (name · email, code · mobile); one column on phones.
            'defaultFieldSize' => 'auto',
            'fields' => [
                ...$fields,
                ['id' => 'donor', 'type' => 'section', 'label' => 'Your details', 'description' => 'For the organisers\' records; we email you when your donation is received.'],
                ['id' => 'name', 'label' => 'Full name', 'type' => 'text', 'required' => true, 'maxLength' => 255],
                // Their own email and mobile: Verify, then a tick (user-interface "verify": "self").
                ['id' => 'email', 'label' => 'Email', 'type' => 'email', 'readonly' => true, 'helperText' => 'Your account\'s email: the confirmation goes here.', 'verify' => 'self'],
                ['id' => 'phone_code', 'label' => 'Country code', 'type' => 'select', 'default' => Phone::defaultCode(), 'options' => Phone::options()],
                ['id' => 'phone', 'label' => 'Mobile', 'type' => 'tel', 'required' => true, 'maxLength' => 20, 'placeholder' => 'e.g. 98000 00000', 'codeField' => 'phone_code', 'verify' => 'self'],
                // Master data (filled in when the form is served): an admin's change shows at once.
                ['id' => 'gender', 'label' => 'Gender (optional)', 'type' => 'select'] + MasterList::from(PersonGender::LIST),
                // "Save my gender to my profile", while none is saved.
                ...PersonGender::fields(),
                ['id' => 'address', 'label' => 'Address (optional)', 'type' => 'textarea', 'rows' => 2, 'maxLength' => 500],
                // Set when changing a donation not yet paid (its order).
                ['id' => 'order', 'type' => 'hidden'],
            ],
        ];
    }

    /** @return array<int, array{value: string, label: string}> */
    private static function choices(array $map): array
    {
        return array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys($map), $map);
    }

    /** The payer, after paying by UPI: the UTR and the screenshot (form on the pay page, {uid} = the order), as the organisation asks. */
    public static function proof(?array $fields = null): array
    {
        $fields ??= ['utr' => ProofFields::REQUIRED, 'proof' => ProofFields::REQUIRED];
        $utr = ['id' => 'utr', 'label' => 'UPI transaction ID (UTR)', 'type' => 'text', 'required' => $fields['utr'] === ProofFields::REQUIRED, 'maxLength' => 32, 'placeholder' => 'e.g. 412345678901',
            'helperText' => 'The 12-digit number in your UPI app\'s payment details (also called UTR or UPI Ref No.).'];
        $screenshot = ['id' => 'proof', 'label' => 'Screenshot of the payment', 'type' => 'file', 'required' => $fields['proof'] === ProofFields::REQUIRED, 'accept' => 'image/png,image/jpeg,image/webp,application/pdf',
            'helperText' => 'JPG, PNG, WEBP or PDF.'];

        return [
            'endpoint' => '/pay/{uid}',
            'method' => 'POST',
            'submitButtonLabel' => 'Submit payment details',
            'submittingLabel' => 'Sending',
            // The pay page shows the message itself (flash).
            'disableSnackbar' => true,
            'allowCancel' => false,
            'defaultFieldSize' => 12,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'fields' => [
                // "Don't ask": no UTR field at all.
                ...($fields['utr'] === ProofFields::HIDDEN ? [] : [$utr]),
                $screenshot,
                // Prefilled with today by the pay page; not in the future (checked on save too).
                ['id' => 'paid_on', 'label' => 'Paid on', 'type' => 'date', 'max' => now()->toDateString()],
            ],
        ];
    }

    /** The payer has checked the order: on to paying (the order is then fixed). */
    public static function start(): array
    {
        return [
            'endpoint' => '/pay/{uid}/start',
            'method' => 'POST',
            'submitButtonLabel' => 'Continue to payment',
            'submittingLabel' => 'Opening payment',
            'disableSnackbar' => true,
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'fields' => [],
        ];
    }

    /** Admins: verify or reject a payment sent ({uid} = the payment). */
    public static function decision(): array
    {
        return [
            'endpoint' => '/payment/payments/{uid}/decision',
            'method' => 'POST',
            'submitButtonLabel' => 'Save decision',
            'allowCancel' => false,
            'defaultFieldSize' => 12,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'fields' => [
                ['id' => 'decision', 'label' => 'Decision', 'type' => 'radio', 'required' => true, 'options' => [
                    ['value' => 'verify', 'label' => 'Verify: the amount and UTR are in the bank statement'],
                    ['value' => 'reject', 'label' => 'Reject: the payer can send the details again'],
                ]],
                ['id' => 'note', 'label' => 'Note (required to reject; the payer sees it)', 'type' => 'textarea', 'rows' => 2, 'maxLength' => 1000],
            ],
        ];
    }

    /** Make (or bring up to date) an organisation's form to record a payment for one order (the order is filled in). */
    public static function syncMarkPaid(Organisation $organisation): string
    {
        $slug = self::MARK_PAID.'-'.strtolower($organisation->uid);
        self::upsert($slug, 'Record a payment: '.$organisation->name, self::markPaid(ProofFields::for((int) $organisation->id)));

        return $slug;
    }

    /**
     * Admins: cash or UPI at the desk, for an order by its reference. With $fields (what the
     * organisation asks for: ProofFields) the order is known, so its reference can't be changed;
     * without, the server checks what is required once it knows the order.
     */
    public static function markPaid(?array $fields = null): array
    {
        $upi = ['showWhen' => ['field' => 'kind', 'equals' => PaymentMethod::KIND_UPI]];

        return [
            'defaultFieldSize' => 'auto',
            'submitButtonLabel' => 'Record payment',
            ...($fields ? [
                'endpoint' => '/payment/orders/{uid}/record', // {uid} = the order
                'method' => 'POST',
                'submittingLabel' => 'Saving',
                'allowCancel' => false,
                // The page it goes back to shows the message (flash).
                'disableSnackbar' => true,
            ] : []),
            'modes' => ['create' => ['endpoint' => '/payment/payments/mark-paid', 'method' => 'POST']]
                + ($fields ? ['edit' => ['allowCancel' => false, 'allowDelete' => false]] : []),
            'fields' => [
                ['id' => 'reference', 'label' => 'Order reference', 'type' => 'text', 'required' => true, 'maxLength' => 48, 'placeholder' => 'e.g. TTV-MEET-0042', 'readonly' => $fields !== null],
                ['id' => 'kind', 'label' => 'Paid by', 'type' => 'select', 'required' => true, 'options' => [
                    ['value' => PaymentMethod::KIND_CASH, 'label' => 'Cash'],
                    ['value' => PaymentMethod::KIND_UPI, 'label' => 'UPI (payment proof)'],
                ]],
                ['id' => 'amount', 'label' => 'Amount received', 'type' => 'number', 'required' => true, 'min' => 0, 'step' => '0.01'],
                // As in the payer's own form: required, optional or (UTR) not asked.
                ...(($fields['utr'] ?? null) === ProofFields::HIDDEN ? [] : [
                    ['id' => 'utr', 'label' => 'UTR (for UPI)', 'type' => 'text', 'maxLength' => 32, 'required' => ($fields['utr'] ?? null) === ProofFields::REQUIRED] + $upi,
                ]),
                ['id' => 'proof', 'label' => 'Screenshot of the payment', 'type' => 'file', 'required' => ($fields['proof'] ?? null) === ProofFields::REQUIRED,
                    'accept' => 'image/png,image/jpeg,image/webp,application/pdf', 'helperText' => 'JPG, PNG, WEBP or PDF.'] + $upi,
                // Not after today where the admin is: checked on save.
                ['id' => 'paid_on', 'label' => 'Paid on', 'type' => 'date'],
                ['id' => 'note', 'label' => 'Note', 'type' => 'textarea', 'rows' => 2, 'maxLength' => 1000],
            ],
        ];
    }

    /** Admins: how the organisation takes money ({uid} = the organisation). */
    public static function settings(): array
    {
        return [
            'endpoint' => '/payment/settings/{uid}',
            'method' => 'PUT',
            'submitButtonLabel' => 'Save payment settings',
            'defaultFieldSize' => 'auto',
            'modes' => ['view' => ['allowDelete' => false], 'edit' => ['allowDelete' => false]],
            'fields' => [
                ['id' => 'online', 'type' => 'section', 'label' => 'Online payments (Razorpay)', 'description' => 'People pay by UPI, card or net banking on a secure page and are confirmed at once; nobody checks screenshots. The money is kept for you under Money, where you ask for it.'],
                ['id' => 'online_enabled', 'label' => 'Take payments online', 'type' => 'checkbox'],
                ['id' => 'fee_bearer', 'label' => 'Who pays the online payment fee', 'type' => 'select', 'default' => '', 'options' => [
                    ['value' => '', 'label' => 'As set for the whole site'],
                    ...self::choices(FeeCalculator::BEARERS),
                ], 'showWhen' => ['field' => 'online_enabled', 'equals' => true]],
                ['id' => 'upi', 'type' => 'section', 'label' => 'UPI', 'description' => 'People pay by scanning a QR with the exact amount and the order reference. A person\'s UPI ID is fine until the organisation\'s bank account is ready.'],
                ['id' => 'upi_enabled', 'label' => 'Take payments by UPI', 'type' => 'checkbox'],
                ['id' => 'upi_id', 'label' => 'UPI ID', 'type' => 'text', 'maxLength' => 256, 'placeholder' => 'e.g. name@okaxis or 9876543210@ybl'],
                ['id' => 'payee_name', 'label' => 'Payee name (as in the UPI app)', 'type' => 'text', 'maxLength' => 100],
                ['id' => 'instructions', 'label' => 'Instructions shown with the QR', 'type' => 'textarea', 'rows' => 2, 'maxLength' => 1000],
                ['id' => 'proof_section', 'type' => 'section', 'label' => 'What payers send after paying', 'description' => 'On the pay page, after the QR. The transaction ID helps you find the payment in your bank statement.'],
                ['id' => 'utr_field', 'label' => 'Transaction ID (UTR)', 'type' => 'radio', 'required' => true, 'default' => ProofFields::REQUIRED, 'options' => self::choices(ProofFields::UTR_CHOICES)],
                ['id' => 'proof_field', 'label' => 'Screenshot of the payment', 'type' => 'radio', 'required' => true, 'default' => ProofFields::REQUIRED, 'options' => self::choices(ProofFields::PROOF_CHOICES)],
                ['id' => 'desk', 'type' => 'section', 'label' => 'At the desk', 'description' => 'Admins record these payments themselves (Payments → Record a payment).'],
                ['id' => 'cash_enabled', 'label' => 'Take cash', 'type' => 'checkbox'],
                ['id' => 'policy', 'type' => 'section', 'label' => 'Refund policy', 'description' => 'Shown on the pay page.'],
                ['id' => 'refund_policy', 'label' => 'Refund and cancellation policy', 'type' => 'textarea', 'rows' => 4, 'maxLength' => 5000],
                ['id' => 'receipts', 'type' => 'section', 'label' => 'Receipts', 'description' => 'On the receipt of every paid order. Fill in the GST rate only if the organisation charges GST: receipts then become tax invoices, with the GST taken as included in the prices (donations have none). Check with your accountant first.'],
                ['id' => 'receipt_name', 'label' => 'Name on the receipt', 'type' => 'text', 'maxLength' => 255, 'helperText' => 'Empty: the organisation\'s name.'],
                ['id' => 'receipt_gstin', 'label' => 'GSTIN', 'type' => 'text', 'maxLength' => 15, 'placeholder' => 'e.g. 19ABCDE1234F1Z5'],
                ['id' => 'receipt_address', 'label' => 'Address on the receipt', 'type' => 'textarea', 'rows' => 2, 'maxLength' => 500],
                ['id' => 'receipt_gst_rate', 'label' => 'GST rate, %', 'type' => 'number', 'min' => 0, 'max' => 40, 'step' => '0.01', 'helperText' => 'Empty: no GST.'],
                ['id' => 'receipt_sac', 'label' => 'SAC code', 'type' => 'text', 'maxLength' => 12],
            ],
        ];
    }

    private static function settingsNotOnline(): array
    {
        $schema = self::settings();
        $schema['fields'] = array_values(array_filter($schema['fields'], fn (array $field) => ! in_array($field['id'], ['online', 'online_enabled', 'fee_bearer'], true)));

        return $schema;
    }

    /** Super-admins: the site's Razorpay account, the fees and the withdrawals. Secrets are never sent to the browser. */
    public static function online(): array
    {
        return [
            'endpoint' => '/payment/online',
            'method' => 'PUT',
            'submitButtonLabel' => 'Save',
            'defaultFieldSize' => 'auto',
            'modes' => ['view' => ['allowDelete' => false], 'edit' => ['allowDelete' => false]],
            'fields' => [
                ['id' => 'account', 'type' => 'section', 'label' => 'Razorpay account', 'description' => 'Every organisation that turns online payments on is paid through this account. Keys: Razorpay dashboard, Account & Settings, API keys.'],
                ['id' => 'razorpay_enabled', 'label' => 'Razorpay on', 'type' => 'checkbox', 'helperText' => 'Off: nobody can pay online; manual UPI and cash go on as they are.'],
                ['id' => 'razorpay_key_id', 'label' => 'Key ID', 'type' => 'text', 'maxLength' => 100, 'placeholder' => 'rzp_test_… or rzp_live_…'],
                ['id' => 'razorpay_key_secret', 'label' => 'Key secret', 'type' => 'password', 'maxLength' => 200, 'placeholder' => 'Leave empty to keep the one saved'],
                ['id' => 'razorpay_webhook_secret', 'label' => 'Webhook secret', 'type' => 'password', 'maxLength' => 200, 'placeholder' => 'Leave empty to keep the one saved'],
                ['id' => 'fees', 'type' => 'section', 'label' => 'Fees', 'description' => 'Razorpay\'s own figure is used for each payment when it gives one.'],
                ['id' => 'gateway_fee_percent', 'label' => 'Razorpay fee, %', 'type' => 'number', 'required' => true, 'min' => 0, 'max' => 20, 'step' => '0.01'],
                ['id' => 'platform_fee_percent', 'label' => 'Our own fee, %', 'type' => 'number', 'required' => true, 'min' => 0, 'max' => 30, 'step' => '0.01'],
                ['id' => 'fee_gst_percent', 'label' => 'GST on the fees, %', 'type' => 'number', 'required' => true, 'min' => 0, 'max' => 40, 'step' => '0.01'],
                ['id' => 'fee_bearer', 'label' => 'Who pays the fees', 'type' => 'select', 'required' => true, 'options' => self::choices(FeeCalculator::BEARERS), 'helperText' => 'An organisation can choose for itself in its payment settings.'],
                ['id' => 'withdrawals', 'type' => 'section', 'label' => 'Withdrawals'],
                ['id' => 'withdrawal_hold_days', 'label' => 'Days before money can be withdrawn', 'type' => 'number', 'required' => true, 'min' => 0, 'max' => 60, 'helperText' => 'After each payment; for an event, after it is over.'],
                ['id' => 'payout_pause_hours', 'label' => 'Hours withdrawals wait after bank details change', 'type' => 'number', 'required' => true, 'min' => 0, 'max' => 336],
                ['id' => 'withdrawal_min', 'label' => 'Smallest withdrawal, ₹', 'type' => 'number', 'required' => true, 'min' => 0, 'step' => '1'],
            ],
        ];
    }

    /** Organisation admins: where their money is sent. The account number saved is never sent back, only its last digits. */
    public static function payout(): array
    {
        $bank = ['showWhen' => ['field' => 'kind', 'equals' => PayoutAccount::KIND_BANK]];

        return [
            'endpoint' => '/payment/money/{uid}/payout',
            'method' => 'PUT',
            'submitButtonLabel' => 'Save',
            'allowCancel' => false,
            'defaultFieldSize' => 'auto',
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'fields' => [
                ['id' => 'kind', 'label' => 'Send it to', 'type' => 'radio', 'required' => true, 'default' => PayoutAccount::KIND_BANK, 'options' => [
                    ['value' => PayoutAccount::KIND_BANK, 'label' => 'A bank account'],
                    ['value' => PayoutAccount::KIND_UPI, 'label' => 'A UPI ID'],
                ]],
                ['id' => 'holder', 'label' => 'Account holder\'s name', 'type' => 'text', 'required' => true, 'maxLength' => 100],
                ['id' => 'account_number', 'label' => 'Account number', 'type' => 'text', 'required' => true, 'maxLength' => 24] + $bank,
                ['id' => 'account_number_again', 'label' => 'Account number again', 'type' => 'text', 'required' => true, 'maxLength' => 24] + $bank,
                ['id' => 'ifsc', 'label' => 'IFSC', 'type' => 'text', 'required' => true, 'maxLength' => 11, 'placeholder' => 'e.g. HDFC0001234'] + $bank,
                ['id' => 'upi_id', 'label' => 'UPI ID', 'type' => 'text', 'required' => true, 'maxLength' => 256, 'placeholder' => 'e.g. name@okaxis', 'showWhen' => ['field' => 'kind', 'equals' => PayoutAccount::KIND_UPI]],
            ],
        ];
    }

    /** Organisation admins: ask for the money ({uid} = the organisation). */
    public static function withdraw(): array
    {
        return [
            'endpoint' => '/payment/money/{uid}/withdraw',
            'method' => 'POST',
            'submitButtonLabel' => 'Ask for the money',
            'submittingLabel' => 'Asking',
            'allowCancel' => false,
            'disableSnackbar' => true,
            'defaultFieldSize' => 'auto',
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'fields' => [
                ['id' => 'amount', 'label' => 'Amount, ₹', 'type' => 'number', 'required' => true, 'min' => 1, 'step' => '0.01'],
                ['id' => 'note', 'label' => 'Note (optional)', 'type' => 'text', 'maxLength' => 500],
            ],
        ];
    }

    public static function withdrawalCancel(): array
    {
        return [
            'endpoint' => '/payment/withdrawals/{uid}/cancel',
            'method' => 'POST',
            'submitButtonLabel' => 'Cancel this withdrawal',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'fields' => [],
        ];
    }

    public static function withdrawalDecision(): array
    {
        return [
            'endpoint' => '/payment/withdrawals/{uid}/decision',
            'method' => 'POST',
            'submitButtonLabel' => 'Save',
            'allowCancel' => false,
            'defaultFieldSize' => 12,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'fields' => [
                ['id' => 'decision', 'label' => 'Decision', 'type' => 'radio', 'required' => true, 'options' => [
                    ['value' => 'sending', 'label' => 'Sending it now: they can no longer cancel it'],
                    ['value' => 'paid', 'label' => 'Sent: the money has been transferred'],
                    ['value' => 'reject', 'label' => 'Refuse: the money stays with the organisation\'s balance'],
                ]],
                ['id' => 'transfer_reference', 'label' => 'Bank reference (UTR)', 'type' => 'text', 'required' => true, 'maxLength' => 64, 'showWhen' => ['field' => 'decision', 'equals' => 'paid']],
                ['id' => 'transferred_on', 'label' => 'Sent on', 'type' => 'date', 'showWhen' => ['field' => 'decision', 'equals' => 'paid']],
                ['id' => 'reason', 'label' => 'Why (the organisation sees it)', 'type' => 'textarea', 'rows' => 2, 'required' => true, 'maxLength' => 1000, 'showWhen' => ['field' => 'decision', 'equals' => 'reject']],
            ],
        ];
    }

    private static function upsert(string $slug, string $name, array $schema): void
    {
        if (! Schema::hasTable('form_schemas')) {
            return;
        }

        $existing = DB::table('form_schemas')->where('slug', $slug)->first(['uid', 'created_at']);
        DB::table('form_schemas')->updateOrInsert(['slug' => $slug], [
            ...Author::system(),
            'uid' => $existing->uid ?? Uid::make(),
            'name' => $name,
            'description' => "Payment module form ({$slug}); payment:seed rebuilds it",
            'schema' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => 'active',
            'created_at' => $existing->created_at ?? now(),
            'updated_at' => now(),
        ]);
    }
}
