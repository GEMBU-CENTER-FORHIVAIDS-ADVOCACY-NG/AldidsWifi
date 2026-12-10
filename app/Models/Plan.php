<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $team_id
 * @property string $name
 * @property string $price
 * @property string|null $currency
 * @property int|null $duration_minutes
 * @property int|null $data_limit_bytes
 * @property string|null $rate_limit
 * @property int $shared_users
 * @property int|null $validity_days
 * @property string $router_profile_name
 * @property bool $active
 * @property int $sort
 * @property string $source
 * @property-read Collection<int, Voucher> $vouchers
 */
#[Fillable(['team_id', 'name', 'price', 'currency', 'duration_minutes', 'data_limit_bytes', 'rate_limit', 'shared_users', 'validity_days', 'router_profile_name', 'active', 'sort', 'source'])]
class Plan extends Model
{
    /** @use HasFactory<PlanFactory> */
    use BelongsToTenant, HasFactory;

    /** @return HasMany<VoucherBatch, $this> */
    public function voucherBatches(): HasMany
    {
        return $this->hasMany(VoucherBatch::class);
    }

    /** @return HasMany<Voucher, $this> */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'duration_minutes' => 'integer',
            'data_limit_bytes' => 'integer',
            'shared_users' => 'integer',
            'validity_days' => 'integer',
            'active' => 'boolean',
            'sort' => 'integer',
        ];
    }
}
