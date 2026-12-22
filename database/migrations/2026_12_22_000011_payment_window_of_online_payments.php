<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When the payment window of an online payment was opened and closed: who is paying right now. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['window_opened_at', 'window_closed_at'] as $column) {
            if (! Schema::hasColumn('payment_gateway_orders', $column)) {
                Schema::table('payment_gateway_orders', fn (Blueprint $table) => $table->timestamp($column)->nullable());
            }
        }
        if (! Schema::hasIndex('payment_gateway_orders', ['status', 'window_opened_at'])) {
            Schema::table('payment_gateway_orders', fn (Blueprint $table) => $table->index(['status', 'window_opened_at'], 'gateway_orders_window_index'));
        }
    }

    public function down(): void
    {
        Schema::table('payment_gateway_orders', function (Blueprint $table) {
            $table->dropIndex('gateway_orders_window_index');
            $table->dropColumn(['window_opened_at', 'window_closed_at']);
        });
    }
};
