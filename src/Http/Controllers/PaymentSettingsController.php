<?php

namespace Iquesters\Payment\Http\Controllers;

use Iquesters\Payment\Support\PaymentActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Support\OrganisationAccess;
use Iquesters\Organisation\Support\OrganisationContext;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Payment\Gateway\OnlineGateway;
use Iquesters\Payment\Models\PaymentMethod;
use Iquesters\Payment\Services\FeeCalculator;
use Iquesters\Payment\Services\Receipts;
use Iquesters\Payment\Support\PaymentAccess;
use Iquesters\Payment\Support\PaymentForms;
use Iquesters\Payment\Support\ProofFields;
use Iquesters\Payment\Support\UpiLink;

/** Payment settings of an organisation (form schema payment-settings): online (Razorpay), UPI ID and payee name, cash, refund policy, receipts. */
class PaymentSettingsController extends Controller
{
    use Loggable;

    private const RECEIPT_FIELDS = [Receipts::META_NAME, Receipts::META_ADDRESS, Receipts::META_GSTIN, Receipts::META_GST_RATE, Receipts::META_SAC];

    /** The organisation worked in, else the first one managed. */
    public function index(Request $request): RedirectResponse
    {
        $ids = PaymentAccess::organisationIds($request->user());
        $context = app()->bound(OrganisationContext::class) ? app(OrganisationContext::class)->current($request->user()) : null;
        $organisation = $context && in_array((int) $context->id, $ids, true)
            ? $context
            : Organisation::query()->whereIn('id', $ids)->orderBy('name')->first();
        abort_unless($organisation, 404, 'Create an organisation first.');

        return redirect()->route('payment.settings.edit', $organisation->uid);
    }

    public function edit(Request $request, string $uid): View
    {
        $organisation = $this->organisation($request, $uid);
        $upi = PaymentMethod::query()->where('organisation_id', $organisation->id)->where('kind', PaymentMethod::KIND_UPI)->first();
        $cash = PaymentMethod::query()->where('organisation_id', $organisation->id)->where('kind', PaymentMethod::KIND_CASH)->first();

        $online = PaymentMethod::query()->where('organisation_id', $organisation->id)->where('kind', PaymentMethod::KIND_RAZORPAY)->first();

        return view('payment::settings', [
            'organisation' => $organisation,
            'organisations' => Organisation::query()->whereIn('id', PaymentAccess::organisationIds($request->user()))->orderBy('name')->get(['uid', 'name']),
            'formId' => PaymentForms::SETTINGS,
            'formData' => [
                'uid' => $organisation->uid,
                'online_enabled' => (bool) $online?->is_active,
                'fee_bearer' => (string) $online?->setting('fee_bearer'),
                ...collect(self::RECEIPT_FIELDS)->mapWithKeys(fn ($f) => [$f => $organisation->getMetaValue($f)])->all(),
                'upi_enabled' => (bool) $upi?->is_active,
                'upi_id' => $upi?->setting('upi_id'),
                'payee_name' => $upi?->setting('payee_name'),
                'instructions' => $upi?->setting('instructions'),
                'utr_field' => ProofFields::for((int) $organisation->id)['utr'],
                'proof_field' => ProofFields::for((int) $organisation->id)['proof'],
                'cash_enabled' => (bool) $cash?->is_active,
                'refund_policy' => $organisation->getMetaValue('refund_policy'),
            ],
        ]);
    }

    public function update(Request $request, OnlineGateway $gateway, string $uid): JsonResponse
    {
        $organisation = $this->organisation($request, $uid);
        $data = $request->validate([
            'upi_enabled' => ['nullable', 'boolean'],
            'upi_id' => ['nullable', 'string', 'max:256', 'required_if:upi_enabled,1,true'],
            'payee_name' => ['nullable', 'string', 'max:100', 'required_if:upi_enabled,1,true'],
            'instructions' => ['nullable', 'string', 'max:1000'],
            'utr_field' => ['nullable', Rule::in(array_keys(ProofFields::UTR_CHOICES))],
            'proof_field' => ['nullable', Rule::in(array_keys(ProofFields::PROOF_CHOICES))],
            'cash_enabled' => ['nullable', 'boolean'],
            'refund_policy' => ['nullable', 'string', 'max:5000'],
            'online_enabled' => ['nullable', 'boolean'],
            'fee_bearer' => ['nullable', Rule::in(array_keys(FeeCalculator::BEARERS))],
            Receipts::META_NAME => ['nullable', 'string', 'max:255'],
            Receipts::META_ADDRESS => ['nullable', 'string', 'max:500'],
            Receipts::META_GSTIN => ['nullable', 'string', 'max:15', 'regex:'.Receipts::GSTIN_PATTERN.'i', 'required_with:'.Receipts::META_GST_RATE],
            Receipts::META_GST_RATE => ['nullable', 'numeric', 'between:0,40'],
            Receipts::META_SAC => ['nullable', 'string', 'max:12'],
        ], [
            Receipts::META_GSTIN.'.regex' => 'A GSTIN has 15 characters, e.g. 19ABCDE1234F1Z5.',
            Receipts::META_GSTIN.'.required_with' => 'Charging GST needs the GSTIN.',
        ]);
        $online = (bool) ($data['online_enabled'] ?? false);
        if ($online && ! $gateway->ready() && PaymentMethod::onlineFor((int) $organisation->id) === null) {
            return response()->json(['success' => false, 'message' => 'Online payments aren\'t set up on this site yet.', 'errors' => ['online_enabled' => ['Online payments aren\'t set up on this site yet: ask its owner.']]], 422);
        }
        // Spaces dropped and lower case: "98765 43210@YBL" is saved as 9876543210@ybl.
        $data['upi_id'] = UpiLink::normalise($data['upi_id'] ?? '');
        if ($data['upi_id'] !== '' && ! UpiLink::isValidId($data['upi_id'])) {
            return response()->json(['success' => false, 'message' => 'Check the UPI ID.', 'errors' => ['upi_id' => ['A UPI ID looks like name@bank or mobile@bank (e.g. rahul.sen@okaxis or 9876543210@ybl).']]], 422);
        }

        $userId = (int) $request->user()->id;
        $before = PaymentActivity::settings($organisation);
        DB::transaction(function () use ($organisation, $data, $userId, $online) {
            // Never set up and not asked for now: nothing to keep.
            if ($online || PaymentMethod::query()->where('organisation_id', $organisation->id)->where('kind', PaymentMethod::KIND_RAZORPAY)->exists()) {
                PaymentMethod::query()->updateOrCreate(
                    ['organisation_id' => $organisation->id, 'kind' => PaymentMethod::KIND_RAZORPAY],
                    ['label' => 'Online', 'is_active' => $online, 'updated_by' => $userId, 'fee_bearer' => ($data['fee_bearer'] ?? '') !== '' ? (string) $data['fee_bearer'] : null]
                );
            }
            foreach (self::RECEIPT_FIELDS as $field) {
                $value = trim((string) ($data[$field] ?? ''));
                if ($value !== (string) $organisation->getMetaValue($field)) {
                    $organisation->setMetaValue($field, $field === Receipts::META_GSTIN ? strtoupper($value) : $value);
                }
            }
            PaymentMethod::query()->updateOrCreate(
                ['organisation_id' => $organisation->id, 'kind' => PaymentMethod::KIND_UPI],
                ['label' => 'UPI', 'is_active' => (bool) ($data['upi_enabled'] ?? false), 'updated_by' => $userId,
                    'upi_id' => trim((string) ($data['upi_id'] ?? '')) ?: null,
                    'payee_name' => trim((string) ($data['payee_name'] ?? '')) ?: null,
                    'instructions' => trim((string) ($data['instructions'] ?? '')) ?: null,
                    // What payers send (not sent: as before, else the module settings).
                    'utr_field' => $data['utr_field'] ?? ProofFields::for((int) $organisation->id)['utr'],
                    'proof_field' => $data['proof_field'] ?? ProofFields::for((int) $organisation->id)['proof'],
                ]
            );
            PaymentMethod::query()->updateOrCreate(
                ['organisation_id' => $organisation->id, 'kind' => PaymentMethod::KIND_CASH],
                ['label' => 'Cash', 'is_active' => (bool) ($data['cash_enabled'] ?? false), 'updated_by' => $userId]
            );
            $organisation->setMetaValue('refund_policy', trim((string) ($data['refund_policy'] ?? '')));
        });

        // The pay page's details form follows the choices.
        PaymentForms::syncProof($organisation);
        static::logInfo('Payment settings saved', ['organisation' => $organisation->uid, 'online' => $online, 'by' => $userId]);
        PaymentActivity::settingsChanged($organisation, $before, $userId);

        return response()->json(['success' => true, 'message' => 'Payment settings saved.']);
    }

    private function organisation(Request $request, string $uid): Organisation
    {
        $organisation = Organisation::query()->where('uid', $uid)->firstOrFail();
        abort_unless(OrganisationAccess::canAdminister($request->user(), $organisation), 404);

        return $organisation;
    }
}
