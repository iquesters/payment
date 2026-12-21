<?php

namespace Iquesters\Payment\Models;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Payment\Gateway\RazorpayGateway;

/**
 * One movement of an organisation's online money: added (+) or taken (-). Rows
 * are only ever added, never changed, so the balance is their sum. `key` names
 * what the row is about, so the same thing can't be entered twice.
 */
class LedgerEntry extends Model
{
    public const COLLECTION = 'collection';

    public const GATEWAY_FEE = 'gateway_fee';

    public const PLATFORM_FEE = 'platform_fee';

    public const REFUND = 'refund';

    public const WITHDRAWAL = 'withdrawal';

    public const WITHDRAWAL_RETURNED = 'withdrawal_returned';

    public const LABELS = [
        self::COLLECTION => 'Payment received',
        self::GATEWAY_FEE => 'Payment fee',
        self::PLATFORM_FEE => 'Service fee',
        self::REFUND => 'Refund',
        self::WITHDRAWAL => 'Withdrawal',
        self::WITHDRAWAL_RETURNED => 'Withdrawal returned',
    ];

    protected $table = 'payment_ledger';

    protected $fillable = [
        'uid', 'organisation_id', 'type', 'amount', 'currency', 'order_id', 'payment_id', 'withdrawal_id',
        'key', 'note', 'available_at', 'created_by',
    ];

    protected $casts = ['amount' => 'decimal:2', 'available_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(fn (self $entry) => $entry->uid ??= Uid::make());
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function withdrawal(): BelongsTo
    {
        return $this->belongsTo(Withdrawal::class);
    }

    /**
     * Only real money: without what was paid with the gateway's test keys (no money moved).
     * Every sum or list of the ledger goes through this.
     *
     * @template T of Builder
     *
     * @param  T  $query  on payment_ledger
     * @return T
     */
    public static function real(Builder $query): Builder
    {
        return $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payment_gateway_orders')
            ->whereColumn('payment_gateway_orders.payment_id', 'payment_ledger.payment_id')
            ->where('payment_gateway_orders.account', 'like', RazorpayGateway::TEST_KEY.'%'));
    }

    public function label(): string
    {
        return self::LABELS[$this->type] ?? ucfirst(str_replace('_', ' ', (string) $this->type));
    }
}
