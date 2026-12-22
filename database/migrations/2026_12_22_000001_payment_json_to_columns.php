<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Database\SchemaHardening;

/**
 * No JSON in the payment tables (team rule: entity tables have normal columns only, a list its
 * own table):
 *
 * - payment_methods.settings → upi_id, payee_name, instructions, utr_field, proof_field, fee_bearer;
 * - payment_receipts.data (the receipt as it was on the day) → columns, and its lines →
 *   payment_receipt_lines.
 *
 * Every row is converted; down() puts the JSON back. convert*() are public for tools that bring
 * in another app's rows with the old columns.
 */
return new class extends Migration
{
    private const METHOD_KEYS = ['upi_id', 'payee_name', 'instructions', 'utr_field', 'proof_field', 'fee_bearer'];

    public function up(): void
    {
        if (Schema::hasColumn('payment_methods', 'settings')) {
            SchemaHardening::addColumns('payment_methods', function (Blueprint $table) {
                $table->string('upi_id', 100)->nullable()->after('label');
                $table->string('payee_name')->nullable()->after('upi_id');
                $table->text('instructions')->nullable()->after('payee_name');
                // What payers send: required, optional, none (ProofFields).
                $table->string('utr_field', 20)->nullable()->after('instructions');
                $table->string('proof_field', 20)->nullable()->after('utr_field');
                // Online: who pays the fees (FeeCalculator::BEARERS).
                $table->string('fee_bearer', 20)->nullable()->after('proof_field');
            });
            foreach (DB::table('payment_methods')->whereNotNull('settings')->get(['id', 'settings']) as $method) {
                $this->convertMethod($method);
            }
            Schema::table('payment_methods', fn (Blueprint $table) => $table->dropColumn('settings'));
        }

        if (! Schema::hasTable('payment_receipt_lines')) {
            Schema::create('payment_receipt_lines', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('receipt_id');
                $table->string('description', 500);
                $table->unsignedInteger('quantity')->default(1);
                $table->decimal('total', 12, 2)->default(0);
                // Before any discount (e.g. a membership included in a bundle: ₹600 → ₹0).
                $table->decimal('full', 12, 2)->default(0);
                $table->unsignedSmallInteger('sort')->default(0);
                $table->timestamps();

                $table->index(['receipt_id', 'sort']);
                $table->foreign('receipt_id')->references('id')->on('payment_receipts')->cascadeOnDelete();
            });
        }
        if (Schema::hasColumn('payment_receipts', 'data')) {
            SchemaHardening::addColumns('payment_receipts', function (Blueprint $table) {
                $table->string('title', 40)->default('Receipt')->after('number');
                $table->string('seller_name')->default('')->after('title');
                $table->text('seller_address')->nullable()->after('seller_name');
                $table->string('seller_gstin', 20)->nullable()->after('seller_address');
                $table->decimal('seller_gst_rate', 5, 2)->default(0)->after('seller_gstin');
                $table->string('seller_sac', 20)->nullable()->after('seller_gst_rate');
                $table->decimal('subtotal', 12, 2)->default(0)->after('seller_sac');
                $table->decimal('discount', 12, 2)->default(0)->after('subtotal');
                $table->decimal('total', 12, 2)->default(0)->after('discount');
                // GST inside the prices, on a tax invoice only (null: a receipt).
                $table->decimal('tax_rate', 5, 2)->nullable()->after('total');
                $table->decimal('tax_taxable', 12, 2)->nullable()->after('tax_rate');
                $table->decimal('tax_cgst', 12, 2)->nullable()->after('tax_taxable');
                $table->decimal('tax_sgst', 12, 2)->nullable()->after('tax_cgst');
                $table->string('paid_how', 40)->nullable()->after('tax_sgst');
                $table->string('paid_reference', 100)->nullable()->after('paid_how');
                // An online payment's fee added for the payer.
                $table->decimal('payer_fee', 12, 2)->default(0)->after('paid_reference');
                $table->date('paid_on')->nullable()->after('payer_fee');
            });
            foreach (DB::table('payment_receipts')->orderBy('id')->get(['id', 'data']) as $receipt) {
                $this->convertReceipt($receipt);
            }
            Schema::table('payment_receipts', fn (Blueprint $table) => $table->dropColumn('data'));
        }
    }

    /** One method's settings as columns. */
    public function convertMethod(object $method): void
    {
        $settings = json_decode((string) $method->settings, true);
        $settings = is_array($settings) ? $settings : [];
        $values = [];
        foreach (self::METHOD_KEYS as $key) {
            $value = $settings[$key] ?? null;
            $values[$key] = $value === null || $value === '' ? null : (string) $value;
        }
        DB::table('payment_methods')->where('id', $method->id)->update($values);
    }

    /** One receipt's data as columns and lines. */
    public function convertReceipt(object $receipt): void
    {
        $data = json_decode((string) $receipt->data, true);
        $data = is_array($data) ? $data : [];
        $seller = (array) ($data['seller'] ?? []);
        $tax = is_array($data['tax'] ?? null) ? $data['tax'] : null;
        $payment = (array) ($data['payment'] ?? []);
        DB::table('payment_receipts')->where('id', $receipt->id)->update([
            'title' => mb_substr((string) ($data['title'] ?? 'Receipt'), 0, 40),
            'seller_name' => (string) ($seller['name'] ?? ''),
            'seller_address' => ($seller['address'] ?? '') !== '' ? (string) $seller['address'] : null,
            'seller_gstin' => ($seller['gstin'] ?? '') !== '' ? (string) $seller['gstin'] : null,
            'seller_gst_rate' => (float) ($seller['gst_rate'] ?? 0),
            'seller_sac' => ($seller['sac'] ?? '') !== '' ? (string) $seller['sac'] : null,
            'subtotal' => (float) ($data['subtotal'] ?? 0),
            'discount' => (float) ($data['discount'] ?? 0),
            'total' => (float) ($data['total'] ?? 0),
            'tax_rate' => $tax ? (float) ($tax['rate'] ?? 0) : null,
            'tax_taxable' => $tax ? (float) ($tax['taxable'] ?? 0) : null,
            'tax_cgst' => $tax ? (float) ($tax['cgst'] ?? 0) : null,
            'tax_sgst' => $tax ? (float) ($tax['sgst'] ?? 0) : null,
            'paid_how' => ($payment['how'] ?? '') !== '' ? (string) $payment['how'] : null,
            'paid_reference' => ($payment['reference'] ?? '') !== '' ? (string) $payment['reference'] : null,
            'payer_fee' => (float) ($payment['fee'] ?? 0),
            'paid_on' => $data['paid_on'] ?? null,
        ]);
        $now = now();
        // Again after a stop halfway: its lines once.
        DB::table('payment_receipt_lines')->where('receipt_id', $receipt->id)->delete();
        foreach (array_values((array) ($data['lines'] ?? [])) as $sort => $line) {
            DB::table('payment_receipt_lines')->insert([
                'receipt_id' => $receipt->id,
                'description' => mb_substr((string) ($line['description'] ?? ''), 0, 500),
                'quantity' => (int) ($line['quantity'] ?? 1),
                'total' => (float) ($line['total'] ?? 0),
                'full' => (float) ($line['full'] ?? 0),
                'sort' => $sort,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('payment_methods', 'settings')) {
            Schema::table('payment_methods', fn (Blueprint $table) => $table->json('settings')->nullable()->after('label'));
            foreach (DB::table('payment_methods')->get(['id', ...self::METHOD_KEYS]) as $method) {
                $settings = array_filter(array_intersect_key((array) $method, array_flip(self::METHOD_KEYS)), fn ($v) => $v !== null);
                DB::table('payment_methods')->where('id', $method->id)->update(['settings' => $settings === [] ? null : json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            }
            Schema::table('payment_methods', fn (Blueprint $table) => $table->dropColumn(self::METHOD_KEYS));
        }

        if (! Schema::hasColumn('payment_receipts', 'data')) {
            Schema::table('payment_receipts', fn (Blueprint $table) => $table->json('data')->nullable()->after('number'));
            foreach (DB::table('payment_receipts')->get() as $r) {
                $lines = DB::table('payment_receipt_lines')->where('receipt_id', $r->id)->orderBy('sort')->orderBy('id')->get()
                    ->map(fn ($l) => ['description' => $l->description, 'quantity' => (int) $l->quantity, 'total' => (float) $l->total, 'full' => (float) $l->full])->all();
                $data = [
                    'title' => $r->title,
                    'seller' => ['name' => $r->seller_name, 'address' => (string) $r->seller_address, 'gstin' => (string) $r->seller_gstin, 'gst_rate' => (float) $r->seller_gst_rate, 'sac' => (string) $r->seller_sac],
                    'lines' => $lines,
                    'subtotal' => (float) $r->subtotal,
                    'discount' => (float) $r->discount,
                    'total' => (float) $r->total,
                    'tax' => $r->tax_rate === null ? null : ['rate' => (float) $r->tax_rate, 'taxable' => (float) $r->tax_taxable, 'cgst' => (float) $r->tax_cgst, 'sgst' => (float) $r->tax_sgst],
                    'payment' => ['how' => $r->paid_how, 'reference' => $r->paid_reference, 'fee' => (float) $r->payer_fee],
                    'paid_on' => $r->paid_on,
                ];
                DB::table('payment_receipts')->where('id', $r->id)->update(['data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            }
            Schema::table('payment_receipts', fn (Blueprint $table) => $table->dropColumn([
                'title', 'seller_name', 'seller_address', 'seller_gstin', 'seller_gst_rate', 'seller_sac', 'subtotal', 'discount', 'total',
                'tax_rate', 'tax_taxable', 'tax_cgst', 'tax_sgst', 'paid_how', 'paid_reference', 'payer_fee', 'paid_on',
            ]));
            Schema::dropIfExists('payment_receipt_lines');
        }
    }
};
