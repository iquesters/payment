<?php

namespace Iquesters\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Organisation\Models\Organisation;

/** One attempt to pay an order online (the gateway's order, then its payment). */
class GatewayOrder extends Model
{
    public const STATUS_CREATED = 'created';

    public const STATUS_PAID = 'paid';

    /** Paid after its order was already paid or cancelled: the money goes back to the payer. */
    public const STATUS_REFUND_DUE = 'refund_due';

    protected $table = 'payment_gateway_orders';

    protected $fillable = [
        'uid', 'organisation_id', 'order_id', 'payment_id', 'gateway', 'account', 'gateway_order_id', 'gateway_payment_id',
        'status', 'order_amount', 'payer_fee', 'amount', 'currency', 'fee_bearer', 'gateway_fee', 'platform_fee',
        'refunded', 'method', 'error', 'paid_at', 'created_by',
    ];

    protected $casts = [
        'order_amount' => 'decimal:2',
        'payer_fee' => 'decimal:2',
        'amount' => 'decimal:2',
        'gateway_fee' => 'decimal:2',
        'platform_fee' => 'decimal:2',
        'refunded' => 'decimal:2',
        'paid_at' => 'datetime',
        'window_opened_at' => 'datetime',
        'window_closed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $row) {
            $row->uid ??= Uid::make();
            $row->status ??= self::STATUS_CREATED;
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** The payer pays the fees (added to what they pay); else they come out of the organisation's money. */
    public function payerBearsFees(): bool
    {
        return $this->fee_bearer === 'payer';
    }
}
