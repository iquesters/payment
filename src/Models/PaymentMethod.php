<?php

namespace Iquesters\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Foundation\Support\Uid;

/** How an organisation takes money: UPI to its UPI ID (shown as a QR), cash… */
class PaymentMethod extends Model
{
    public const KIND_UPI = 'upi_manual';

    public const KIND_CASH = 'cash';

    /** Online, through the operator's Razorpay account (settings: fee_bearer). */
    public const KIND_RAZORPAY = 'razorpay';

    /** What an admin can record at the desk. */
    public const KINDS = [self::KIND_UPI, self::KIND_CASH];

    public const KIND_LABELS = [self::KIND_UPI => 'UPI', self::KIND_CASH => 'Cash', self::KIND_RAZORPAY => 'Online'];

    protected $table = 'payment_methods';

    /** Its settings, each a column (UPI: upi_id, payee_name, instructions, utr_field, proof_field; online: fee_bearer). */
    public const SETTINGS = ['upi_id', 'payee_name', 'instructions', 'utr_field', 'proof_field', 'fee_bearer'];

    protected $fillable = ['uid', 'organisation_id', 'kind', 'label', ...self::SETTINGS, 'is_active', 'sort', 'created_by', 'updated_by'];

    protected $casts = ['is_active' => 'boolean'];

    protected static function booted(): void
    {
        static::creating(fn (self $method) => $method->uid ??= Uid::make());
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return in_array($key, self::SETTINGS, true) ? ($this->getAttribute($key) ?? $default) : $default;
    }

    /** "UPI", "Cash", "Online". */
    public static function kindLabel(?string $kind): string
    {
        return self::KIND_LABELS[$kind] ?? 'UPI';
    }

    public static function onlineFor(int $organisationId): ?self
    {
        return self::query()->where('organisation_id', $organisationId)->where('kind', self::KIND_RAZORPAY)->where('is_active', true)->first();
    }

    public static function upiFor(int $organisationId): ?self
    {
        return self::query()->where('organisation_id', $organisationId)->where('kind', self::KIND_UPI)->where('is_active', true)->first();
    }
}
