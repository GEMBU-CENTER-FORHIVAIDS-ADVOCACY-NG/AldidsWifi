<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\CashMovementType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SaleStatus;
use Carbon\CarbonInterface;
use Database\Factories\CashShiftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $team_id
 * @property int $cashier_id
 * @property CarbonInterface $opened_at
 * @property string $opening_float
 * @property CarbonInterface|null $closed_at
 * @property string|null $expected_cash
 * @property string|null $counted_cash
 * @property string|null $variance
 * @property string|null $notes
 * @property int $paid_sales_count
 * @property-read Collection<int, CashMovement> $movements
 * @property-read Collection<int, Sale> $sales
 */
#[Fillable(['team_id', 'cashier_id', 'opened_at', 'opening_float', 'closed_at', 'expected_cash', 'counted_cash', 'variance', 'notes'])]
class CashShift extends Model
{
    /** @use HasFactory<CashShiftFactory> */
    use BelongsToTenant, HasFactory;

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (CashShift $shift) {
            $shift->opened_at ??= now();
        });
    }

    /** @return BelongsTo<User, $this> */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    /** @return HasMany<CashMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class, 'shift_id');
    }

    /** @return HasMany<Sale, $this> */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class, 'shift_id');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    /**
     * Expected cash = opening float + confirmed cash sales
     * - payouts/expenses - refunds (cash) + deposits received.
     * Money is handled in minor units to avoid float drift.
     */
    public function computeExpectedCash(): string
    {
        $cash = (int) round(((float) $this->opening_float) * 100);

        $cash += (int) $this->sales()
            ->where('sales.status', SaleStatus::Paid->value)
            ->join('payments', 'payments.sale_id', '=', 'sales.id')
            ->where('payments.method', PaymentMethod::Cash->value)
            ->where('payments.status', PaymentStatus::Confirmed->value)
            ->sum('payments.amount') * 100;

        foreach ($this->movements()->get() as $movement) {
            $amount = (int) round(((float) $movement->amount) * 100);
            $cash += match ($movement->type) {
                // Deposit = cash put into the drawer; handover = cash handed over.
                CashMovementType::Deposit => $amount,
                default => -$amount,
            };
        }

        return number_format($cash / 100, 2, '.', '');
    }

    /**
     * Close the shift with the counted cash; variance = counted - expected.
     */
    public function close(float $countedCash, ?string $notes = null): void
    {
        $expected = $this->computeExpectedCash();
        $this->expected_cash = $expected;
        $this->counted_cash = number_format($countedCash, 2, '.', '');
        $this->variance = number_format($countedCash - (float) $expected, 2, '.', '');
        $this->closed_at = now();
        if ($notes !== null) {
            $this->notes = $notes;
        }
        $this->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'opening_float' => 'decimal:2',
            'expected_cash' => 'decimal:2',
            'counted_cash' => 'decimal:2',
            'variance' => 'decimal:2',
        ];
    }
}
