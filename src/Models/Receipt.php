<?php

namespace Iquesters\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Organisation\Models\Organisation;

/** The receipt of a paid order: its number, and the seller, items and tax as they were then. */
class Receipt extends Model
{
    protected $table = 'payment_receipts';

    protected $fillable = ['uid', 'organisation_id', 'order_id', 'number', 'data', 'issued_at'];

    protected $casts = ['data' => 'array', 'issued_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(fn (self $row) => $row->uid ??= Uid::make());
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }
}
