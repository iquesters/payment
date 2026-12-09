<?php

use Illuminate\Database\Migrations\Migration;
use Iquesters\Foundation\Database\UidUpgrade;

/**
 * Payment and payment method uids become UUIDv7 (foundation Support\Uid):
 * each old ULID becomes its UUID by the fixed rule, and is kept in `legacy_uid`.
 * Nothing is deleted, and it can run again.
 */
return new class extends Migration
{
    private const TABLES = ['payment_methods', 'payments'];

    public function up(): void
    {
        UidUpgrade::tables(self::TABLES);
    }

    public function down(): void
    {
        UidUpgrade::restore(self::TABLES);
    }
};
