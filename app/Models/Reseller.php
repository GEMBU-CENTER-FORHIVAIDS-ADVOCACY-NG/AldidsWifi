<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $team_id
 * @property string $name
 * @property string|null $phone
 * @property string $discount_pct
 * @property string $commission_pct
 * @property string $wallet_balance
 * @property string $credit_limit
 * @property string $status
 * @property int|null $user_id
 * @property-read Collection<int, ResellerTransaction> $transactions
 */
#[Fillable(['team_id', 'name', 'phone', 'discount_pct', 'commission_pct', 'wallet_balance', 'credit_limit', 'status', 'user_id'])]
class Reseller extends Model
{
    use BelongsToTenant;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Sale, $this> */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    /** @return HasMany<ResellerTransaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(ResellerTransaction::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'discount_pct' => 'decimal:2',
            'commission_pct' => 'decimal:2',
            'wallet_balance' => 'decimal:2',
            'credit_limit' => 'decimal:2',
        ];
    }
}
