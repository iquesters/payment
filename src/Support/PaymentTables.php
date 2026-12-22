<?php

namespace Iquesters\Payment\Support;

use Iquesters\Foundation\Support\Author;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Support\Uid;

/** The module's generic tables that aren't made by its menu. */
class PaymentTables
{
    /** Made by the menu (PaymentSeeder). */
    public const WITHDRAWALS = 'payment-withdrawal-table';

    /** An organisation's money movements, on its Money page. */
    public const LEDGER = 'payment-ledger-table';

    /** The table's uid, for its /list page; null when it isn't there. */
    public static function uid(string $slug): ?string
    {
        return Schema::hasTable('table_schemas') ? DB::table('table_schemas')->where('slug', $slug)->value('uid') : null;
    }

    /** The ledger's table schema (made or brought up to date), as user-interface's TableSchema. */
    public static function ledger()
    {
        $model = 'Iquesters\UserInterface\Models\TableSchema';
        if (! class_exists($model) || ! Schema::hasTable('table_schemas')) {
            return null;
        }
        $schema = [
            'entity' => 'payment_ledger',
            // Replaced per organisation by its Money page.
            'data_url' => '/payment/money/data',
            'dt-options' => [
                'columns' => [
                    ['data' => 'date', 'title' => 'When', 'visible' => true, 'orderable' => false],
                    ['data' => 'what', 'title' => 'What', 'visible' => true, 'orderable' => false],
                    ['data' => 'reference', 'title' => 'Reference', 'visible' => true, 'orderable' => false],
                    ['data' => 'buyer', 'title' => 'Paid by', 'visible' => true, 'orderable' => false],
                    ['data' => 'amount_label', 'title' => 'Amount', 'visible' => true, 'orderable' => false],
                    ['data' => 'available', 'title' => 'Available', 'visible' => true, 'orderable' => false],
                ],
                'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
            ],
            'default_view_mode' => 'table',
        ];
        $row = DB::table('table_schemas')->where('slug', self::LEDGER)->first();
        $values = ['schema' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => now()];
        if (! $row) {
            DB::table('table_schemas')->insert($values + [
                ...Author::system(),
                'uid' => Uid::make(),
                'slug' => self::LEDGER,
                'name' => 'Money',
                'description' => 'Every payment received online, fee, refund and withdrawal',
                'status' => 'active',
                'created_at' => now(),
            ]);
        } elseif (json_decode((string) $row->schema, true) != $schema) {
            DB::table('table_schemas')->where('id', $row->id)->update($values);
        }

        return $model::query()->where('slug', self::LEDGER)->first();
    }
}
