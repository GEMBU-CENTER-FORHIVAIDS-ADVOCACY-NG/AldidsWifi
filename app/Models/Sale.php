<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\SaleChannel;
use App\Enums\SaleStatus;
use Database\Factories\SaleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Unified sales ledger row (every channel).
 *
 * @property int $id
 * @property int $team_id
 * @property string|null $receipt_no
 * @property SaleChannel $channel
 * @property SaleStatus $status
 * @property int|null $customer_id
 * @property string $subtotal
 * @property string $discount
 * @property string $tax
 * @property string $total
 * @property string|null $currency
 * @property int|null $cashier_id
 * @property int|null $shift_id
 * @property int|null $reseller_id
 * @property string|null $mac_address
 * @property string|null $ip
 * @property string|null $notes
 * @property int|null $voided_by
 * @property Carbon|null $voided_at
 * @property string|null $void_reason
 * @property string|null $reference
 * @property-read Customer|null $customer
 * @property-read User|null $cashier
 * @property-read CashShift|null $shift
 * @property-read Reseller|null $reseller
 * @property-read Collection<int, SaleItem> $items
 * @property-read Collection<int, Payment> $payments
 */
#[Fillable(['team_id', 'receipt_no', 'channel', 'status', 'customer_id', 'subtotal', 'discount', 'tax', 'total', 'currency', 'cashier_id', 'shift_id', 'reseller_id', 'mac_address', 'ip', 'notes', 'voided_by', 'voided_at', 'void_reason', 'reference'])]
class Sale extends Model
{
    /** @use HasFactory<SaleFactory> */
    use BelongsToTenant, HasFactory;

    /** @return HasMany<SaleItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function voidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    /** @return BelongsTo<CashShift, $this> */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashShift::class, 'shift_id');
    }

    /** @return BelongsTo<Reseller, $this> */
    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => SaleChannel::class,
            'status' => SaleStatus::class,
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'tax' => 'decimal:2',
            'total' => 'decimal:2',
            'voided_at' => 'datetime',
        ];
    }
}
