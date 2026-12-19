<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Online payments (Razorpay, on the operator's own account): each attempt to pay
 * an order online, the gateway's messages already handled, every organisation's
 * money (ledger), where to send it, its withdrawals, and receipts. Only additions.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_gateway_orders')) {
            Schema::create('payment_gateway_orders', function (Blueprint $table) {
                $table->id();
                $table->string('uid', 36)->unique();
                $table->unsignedBigInteger('organisation_id');
                $table->unsignedBigInteger('order_id');
                $table->unsignedBigInteger('payment_id')->nullable();
                $table->string('gateway', 24)->default('razorpay');
                // The gateway account it was made in (its public key id: test or live).
                $table->string('account', 64)->nullable();
                // The gateway's ids: order_XXXX, and pay_XXXX once paid.
                $table->string('gateway_order_id', 64)->unique();
                $table->string('gateway_payment_id', 64)->nullable()->unique();
                // created | paid | refund_due (paid after the order was already paid or cancelled)
                $table->string('status', 16)->default('created');
                // The order's total, the fee added for the payer, and what the payer is charged.
                $table->decimal('order_amount', 12, 2);
                $table->decimal('payer_fee', 12, 2)->default(0);
                $table->decimal('amount', 12, 2);
                $table->string('currency', 3)->default('INR');
                $table->string('fee_bearer', 16)->default('organiser');
                // Once paid: the gateway's fee with GST (its own figure when it gives one), the operator's fee with GST.
                $table->decimal('gateway_fee', 12, 2)->nullable();
                $table->decimal('platform_fee', 12, 2)->nullable();
                $table->decimal('refunded', 12, 2)->default(0);
                // upi | card | netbanking | wallet…
                $table->string('method', 32)->nullable();
                $table->string('error')->nullable();
                $table->dateTime('paid_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['order_id', 'status']);
                $table->index(['organisation_id', 'status']);
                $table->index('payment_id');
                $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
                $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('payment_gateway_events')) {
            Schema::create('payment_gateway_events', function (Blueprint $table) {
                $table->id();
                $table->string('gateway', 24)->default('razorpay');
                // The gateway's id of the message: the same one is never handled twice.
                $table->string('event_id', 100);
                $table->string('type', 64);
                $table->dateTime('handled_at')->nullable();
                $table->timestamps();

                $table->unique(['gateway', 'event_id']);
            });
        }

        if (! Schema::hasTable('payment_withdrawals')) {
            Schema::create('payment_withdrawals', function (Blueprint $table) {
                $table->id();
                $table->string('uid', 36)->unique();
                $table->unsignedBigInteger('organisation_id');
                $table->string('reference', 48);
                $table->decimal('amount', 12, 2);
                $table->string('currency', 3)->default('INR');
                // requested | paid | rejected | cancelled
                $table->string('status', 16)->default('requested');
                // Where to send it, as it was when asked (encrypted).
                $table->text('payout')->nullable();
                $table->text('note')->nullable();
                // The bank's reference of the transfer, or why it was refused.
                $table->string('transfer_reference', 64)->nullable();
                $table->date('transferred_on')->nullable();
                $table->text('reason')->nullable();
                $table->unsignedBigInteger('requested_by')->nullable();
                $table->unsignedBigInteger('handled_by')->nullable();
                $table->dateTime('handled_at')->nullable();
                $table->timestamps();

                $table->unique(['organisation_id', 'reference']);
                $table->index(['status', 'id']);
                $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('payment_ledger')) {
            Schema::create('payment_ledger', function (Blueprint $table) {
                $table->id();
                $table->string('uid', 36)->unique();
                $table->unsignedBigInteger('organisation_id');
                // collection | gateway_fee | platform_fee | refund | withdrawal | withdrawal_returned
                $table->string('type', 24);
                // Added to (+) or taken from (-) the organisation's money.
                $table->decimal('amount', 12, 2);
                $table->string('currency', 3)->default('INR');
                $table->unsignedBigInteger('order_id')->nullable();
                $table->unsignedBigInteger('payment_id')->nullable();
                $table->unsignedBigInteger('withdrawal_id')->nullable();
                // The same thing is never entered twice (e.g. "collection:pay_XXXX").
                $table->string('key', 100)->unique();
                $table->string('note')->nullable();
                // From when it counts as available to withdraw.
                $table->dateTime('available_at');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['organisation_id', 'available_at']);
                $table->index('payment_id');
                $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('payment_payout_accounts')) {
            Schema::create('payment_payout_accounts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organisation_id')->unique();
                // bank | upi
                $table->string('kind', 8);
                // Encrypted: holder, account_number, ifsc, bank | upi_id.
                $table->text('details');
                // What may be shown: "HDFC Bank ••••1234".
                $table->string('label');
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('payment_receipts')) {
            Schema::create('payment_receipts', function (Blueprint $table) {
                $table->id();
                $table->string('uid', 36)->unique();
                $table->unsignedBigInteger('organisation_id');
                $table->unsignedBigInteger('order_id')->unique();
                $table->string('number', 48);
                // As it was on the day: seller, buyer, lines, tax (a later change doesn't change it).
                $table->json('data');
                $table->dateTime('issued_at');
                $table->timestamps();

                $table->unique(['organisation_id', 'number']);
                $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
                $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_receipts');
        Schema::dropIfExists('payment_payout_accounts');
        Schema::dropIfExists('payment_ledger');
        Schema::dropIfExists('payment_withdrawals');
        Schema::dropIfExists('payment_gateway_events');
        Schema::dropIfExists('payment_gateway_orders');
    }
};
