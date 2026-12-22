<?php

namespace Iquesters\Payment\Database\Seeders;

use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Database\Seeders\BaseSeeder;
use Iquesters\Foundation\Models\Module;
use Iquesters\Payment\Support\PaymentForms;
use Iquesters\Payment\Support\PaymentTables;
use Spatie\Permission\Models\Role;

class PaymentSeeder extends BaseSeeder
{
    /** Sees Payments and Payment settings (data limited to the organisations they administer). */
    public const MANAGE_PERMISSION = 'manage-payments';

    /** Sees My payments (their own orders: donations, passes, memberships). */
    public const USE_PERMISSION = 'view-own-payments';

    /** Super-admins: Razorpay on or off, its keys and the fees. */
    public const ONLINE_PERMISSION = 'manage-online-payments';

    /** Admins manage; everyone signed in (user, member) sees My payments. */
    public const MODULE_ROLES = ['super-admin', 'admin', 'user', 'member'];

    public const PAYMENT_TABLE = 'payment-table';

    public const MINE_TABLE = 'payment-mine-table';

    public const ROW_COMPONENT = 'payment.summary';

    protected string $moduleName = 'payment';

    protected string $description = 'payment module: UPI (QR per order) and cash payments of orders, and their verification';

    protected array $metas = [
        'module_icon' => 'fas fa-indian-rupee-sign',
        'module_sidebar_menu' => [
            [
                'key' => 'my-payments',
                'icon' => 'fas fa-receipt',
                'label' => 'My payments',
                'permission' => self::USE_PERMISSION,
                // The person's own orders (donations, passes, memberships), newest first.
                'table_schema' => [
                    'slug' => self::MINE_TABLE,
                    'name' => 'My payments',
                    'description' => 'What you have paid or given, and what is still to pay',
                    'schema' => [
                        'entity' => 'orders',
                        'data_url' => '/payment/mine/data',
                        'record' => [
                            ['html' => '/payment/mine/{uid}/summary', 'title' => 'Payment'],
                        ],
                        'dt-options' => [
                            'columns' => [
                                ['data' => 'date', 'title' => 'Date', 'visible' => true],
                                ['data' => 'what', 'title' => 'What', 'visible' => true, 'link' => true, 'orderable' => false],
                                ['data' => 'organisation', 'title' => 'Organisation', 'visible' => true],
                                ['data' => 'amount', 'title' => 'Amount', 'visible' => true],
                                ['data' => 'status_label', 'title' => 'Status', 'visible' => true],
                                ['data' => 'kind', 'title' => 'Type', 'visible' => true, 'orderable' => false],
                                ['data' => 'reference', 'title' => 'Order', 'visible' => true],
                            ],
                            'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
                        ],
                    ],
                ],
            ],
            [
                'key' => 'payments',
                'icon' => 'fas fa-money-check',
                'label' => 'Payments',
                'permission' => self::MANAGE_PERMISSION,
                // The generic table: payments sent, waiting ones first (limited to the organisations administered).
                'table_schema' => [
                    'slug' => self::PAYMENT_TABLE,
                    'name' => 'Payments',
                    'description' => 'Payments people sent; check each against the bank statement',
                    'schema' => [
                        'entity' => 'payments',
                        'history' => true,
                        'data_url' => '/payment/payments/data',
                        'create' => ['form' => PaymentForms::MARK_PAID, 'label' => 'Record a payment'],
                        // Each row as a card: the order, a coloured status badge, amount, UTR, a rejection's reason.
                        'row_component' => self::ROW_COMPONENT,
                        'record' => [
                            ['html' => '/payment/payments/{uid}/summary', 'title' => 'Payment'],
                            ['form' => PaymentForms::DECISION, 'mode' => 'edit', 'title' => 'Verify or reject', 'when' => ['is_open' => '1']],
                        ],
                        'dt-options' => [
                            'columns' => [
                                ['data' => 'reference', 'title' => 'Order', 'visible' => true, 'link' => true, 'form-schema-uid' => PaymentForms::DECISION],
                                ['data' => 'buyer', 'title' => 'Paid by', 'visible' => true],
                                ['data' => 'expected', 'title' => 'Expected', 'visible' => true],
                                ['data' => 'amount_label', 'title' => 'Amount', 'visible' => true],
                                ['data' => 'utr', 'title' => 'UTR', 'visible' => true],
                                ['data' => 'kind', 'title' => 'By', 'visible' => true],
                                ['data' => 'status_label', 'title' => 'Status', 'visible' => true],
                                ['data' => 'organisation', 'title' => 'Organisation', 'visible' => true],
                                ['data' => 'submitted_at', 'title' => 'Sent', 'visible' => true],
                            ],
                            'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
                        ],
                        'default_view_mode' => 'inbox',
                    ],
                ],
            ],
            [
                'key' => 'payment-money',
                'icon' => 'fas fa-wallet',
                'label' => 'Money',
                'route' => 'payment.money.index',
                'permission' => self::MANAGE_PERMISSION,
            ],
            [
                'key' => 'payment-withdrawals',
                'icon' => 'fas fa-money-bill-transfer',
                'label' => 'Withdrawals',
                'permission' => self::MANAGE_PERMISSION,
                // Money organisations ask for, waiting ones first.
                'table_schema' => [
                    'slug' => PaymentTables::WITHDRAWALS,
                    'name' => 'Withdrawals',
                    'description' => 'Money collected online, asked for and sent',
                    'schema' => [
                        'entity' => 'payment_withdrawals',
                        'history' => true,
                        'data_url' => '/payment/withdrawals/data',
                        'record' => [
                            ['html' => '/payment/withdrawals/{uid}/summary', 'title' => 'Withdrawal'],
                            ['form' => PaymentForms::WITHDRAWAL_DECISION, 'mode' => 'edit', 'title' => 'Send or refuse', 'when' => ['can_decide' => '1']],
                            ['form' => PaymentForms::WITHDRAWAL_CANCEL, 'mode' => 'edit', 'title' => 'Cancel', 'when' => ['can_cancel' => '1']],
                        ],
                        'dt-options' => [
                            'columns' => [
                                ['data' => 'reference', 'title' => 'Withdrawal', 'visible' => true, 'link' => true],
                                ['data' => 'organisation', 'title' => 'Organisation', 'visible' => true],
                                ['data' => 'amount_label', 'title' => 'Amount', 'visible' => true],
                                ['data' => 'to', 'title' => 'To', 'visible' => true, 'orderable' => false],
                                ['data' => 'status_label', 'title' => 'Status', 'visible' => true],
                                ['data' => 'transfer_reference', 'title' => 'Bank reference', 'visible' => true, 'orderable' => false],
                                ['data' => 'asked_at', 'title' => 'Asked', 'visible' => true],
                            ],
                            'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
                        ],
                        'default_view_mode' => 'inbox',
                    ],
                ],
            ],
            [
                'key' => 'payment-online',
                'icon' => 'fas fa-credit-card',
                'label' => 'Online payments',
                'route' => 'payment.online.edit',
                'permission' => self::ONLINE_PERMISSION,
            ],
            [
                'key' => 'payment-settings',
                'icon' => 'fas fa-gear',
                'label' => 'Payment settings',
                'route' => 'payment.settings.index',
                'permission' => self::MANAGE_PERMISSION,
            ],
        ],
    ];

    /**
     * Its tables as entities (foundation's EntityDefinitions): whose record it is, which fields are
     * personal (masked in logs, in the person's export), what it belongs to. Changed only by this
     * module's own code: the generic entity API may only read them (platform admins).
     */
    protected array $entities = [
        'payment_methods' => ['table_name' => 'payment_methods', 'fields' => [], 'parent' => ['organisations', 'organisation_id'], 'api_writes' => false],
        // No "person": it is the buyer's, with their order; submitted_by may be the organiser who recorded it.
        'payments' => ['table_name' => 'payments', 'fields' => [], 'personal' => ['utr', 'proof_path', 'proof_name', 'note', 'reason'], 'parent' => ['orders', 'order_id'], 'api_writes' => false],
        'payment_receipts' => ['table_name' => 'payment_receipts', 'fields' => [], 'parent' => ['orders', 'order_id'], 'api_writes' => false],
        'payment_receipt_lines' => ['table_name' => 'payment_receipt_lines', 'fields' => [], 'parent' => ['payment_receipts', 'receipt_id'], 'api_writes' => false],
        'payment_gateway_orders' => ['table_name' => 'payment_gateway_orders', 'fields' => [], 'parent' => ['orders', 'order_id'], 'api_writes' => false],
        'payment_gateway_events' => ['table_name' => 'payment_gateway_events', 'fields' => [], 'api_writes' => false],
        'payment_ledger' => ['table_name' => 'payment_ledger', 'fields' => [], 'parent' => ['organisations', 'organisation_id'], 'api_writes' => false],
        'payment_withdrawals' => ['table_name' => 'payment_withdrawals', 'fields' => [], 'parent' => ['organisations', 'organisation_id'], 'api_writes' => false],
        'payment_payout_accounts' => ['table_name' => 'payment_payout_accounts', 'fields' => [], 'personal' => ['details'], 'parent' => ['organisations', 'organisation_id'], 'api_writes' => false],
    ];

    protected array $permissions = [
        self::MANAGE_PERMISSION,
        self::USE_PERMISSION,
        self::ONLINE_PERMISSION,
    ];

    protected function seedCustom(): void
    {
        $roles = collect(self::MODULE_ROLES)->mapWithKeys(fn (string $name) => [$name => Role::findOrCreate($name, 'web')]);
        $roles['admin']->givePermissionTo([self::MANAGE_PERMISSION, self::USE_PERMISSION]);
        $roles['super-admin']->givePermissionTo(self::USE_PERMISSION);
        $roles['user']->givePermissionTo(self::USE_PERMISSION);
        $roles['member']->givePermissionTo(self::USE_PERMISSION);
        Module::where('name', $this->moduleName)->first()?->assignRoles($roles->pluck('id')->all());

        // The module's form schemas (rebuilt on every seed).
        PaymentForms::syncAll();

        // A table made before the row card: given it (an admin's own row_component is kept).
        $table = DB::table('table_schemas')->where('slug', self::PAYMENT_TABLE)->first();
        $schema = $table ? (array) json_decode((string) $table->schema, true) : null;
        if ($schema !== null && empty($schema['row_component'])) {
            $schema['row_component'] = self::ROW_COMPONENT;
            DB::table('table_schemas')->where('id', $table->id)->update(['schema' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => now()]);
        }
    }
}
