<?php

namespace Iquesters\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Commerce\Models\Order;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Organisation\Models\Organisation;

/** The receipt of a paid order: its number, and the seller, items and tax as they were then. */
class Receipt extends Model
{
    protected $table = 'payment_receipts';

    protected $fillable = [
        'uid', 'organisation_id', 'order_id', 'number', 'title',
        'seller_name', 'seller_address', 'seller_gstin', 'seller_gst_rate', 'seller_sac',
        'subtotal', 'discount', 'total', 'tax_rate', 'tax_taxable', 'tax_cgst', 'tax_sgst',
        'paid_how', 'paid_reference', 'payer_fee', 'paid_on', 'issued_at',
    ];

    protected $casts = [
        'issued_at' => 'datetime', 'seller_gst_rate' => 'float', 'subtotal' => 'float', 'discount' => 'float', 'total' => 'float',
        'tax_rate' => 'float', 'tax_taxable' => 'float', 'tax_cgst' => 'float', 'tax_sgst' => 'float', 'payer_fee' => 'float',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $row) => $row->uid ??= Uid::make());
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ReceiptLine::class)->orderBy('sort')->orderBy('id');
    }

    /**
     * The receipt as the page shows it: title, seller, lines, sums, tax (null on a receipt that
     * isn't a tax invoice), payment, paid_on.
     */
    public function toData(): array
    {
        return [
            'title' => (string) $this->title,
            'seller' => [
                'name' => (string) $this->seller_name, 'address' => (string) $this->seller_address, 'gstin' => (string) $this->seller_gstin,
                'gst_rate' => (float) $this->seller_gst_rate, 'sac' => (string) $this->seller_sac,
            ],
            'lines' => $this->lines->map(fn (ReceiptLine $line) => [
                'description' => (string) $line->description, 'quantity' => (int) $line->quantity, 'total' => (float) $line->total, 'full' => (float) $line->full,
            ])->all(),
            'subtotal' => (float) $this->subtotal,
            'discount' => (float) $this->discount,
            'total' => (float) $this->total,
            'tax' => $this->tax_rate === null ? null : [
                'rate' => (float) $this->tax_rate, 'taxable' => (float) $this->tax_taxable, 'cgst' => (float) $this->tax_cgst, 'sgst' => (float) $this->tax_sgst,
            ],
            'payment' => ['how' => $this->paid_how, 'reference' => $this->paid_reference, 'fee' => (float) $this->payer_fee],
            'paid_on' => $this->paid_on,
        ];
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
