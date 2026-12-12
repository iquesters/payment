<?php

namespace Iquesters\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Organisation\Models\Organisation;

/** An organisation asking for its online money; the operator sends it and marks it paid. */
class Withdrawal extends Model
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_PAID = 'paid';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const LABELS = [
        self::STATUS_REQUESTED => 'Waiting',
        self::STATUS_PAID => 'Paid',
        self::STATUS_REJECTED => 'Refused',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    protected $table = 'payment_withdrawals';

    protected $fillable = [
        'uid', 'organisation_id', 'reference', 'amount', 'currency', 'status', 'payout', 'note',
        'transfer_reference', 'transferred_on', 'reason', 'requested_by', 'handled_by', 'handled_at',
    ];

    protected $hidden = ['payout'];

    protected $casts = [
        'amount' => 'decimal:2',
        'payout' => 'encrypted:array',
        'transferred_on' => 'date',
        'handled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $row) {
            $row->uid ??= Uid::make();
            $row->status ??= self::STATUS_REQUESTED;
        });
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_REQUESTED;
    }

    public function statusLabel(): string
    {
        return self::LABELS[$this->status] ?? ucfirst((string) $this->status);
    }
}
