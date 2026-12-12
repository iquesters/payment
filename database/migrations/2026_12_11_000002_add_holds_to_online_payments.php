<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Money held with no end yet (a cancelled event), and withdrawals paused after the bank details change. */
return new class extends Migration
{
    public function up(): void
    {
        // Null: held, with no end yet.
        Schema::table('payment_ledger', fn (Blueprint $table) => $table->dateTime('available_at')->nullable()->change());

        if (! Schema::hasColumn('payment_payout_accounts', 'paused_until')) {
            Schema::table('payment_payout_accounts', fn (Blueprint $table) => $table->dateTime('paused_until')->nullable()->after('label'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payment_payout_accounts', 'paused_until')) {
            Schema::table('payment_payout_accounts', fn (Blueprint $table) => $table->dropColumn('paused_until'));
        }
    }
};
