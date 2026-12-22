<?php

namespace Iquesters\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of a receipt, as it was on the day: what, how many, the amount (and before any discount). */
class ReceiptLine extends Model
{
    protected $table = 'payment_receipt_lines';

    protected $fillable = ['receipt_id', 'description', 'quantity', 'total', 'full', 'sort'];

    protected $casts = ['quantity' => 'integer', 'total' => 'decimal:2', 'full' => 'decimal:2', 'sort' => 'integer'];

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }
}
