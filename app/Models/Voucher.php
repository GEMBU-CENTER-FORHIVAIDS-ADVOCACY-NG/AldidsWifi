<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\VoucherStatus;
use Carbon\CarbonInterface;
use Database\Factories\VoucherFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $team_id
 * @property int $plan_id
 * @property int|null $batch_id
 * @property string $code
 * @property string|null $password
 * @property VoucherStatus $status
 * @property string|null $router_user_id
 * @property CarbonInterface|null $sold_at
 * @property CarbonInterface|null $activated_at
 * @property CarbonInterface|null $expires_at
 * @property string|null $mac_address
 * @property CarbonInterface|null $printed_at
 * @property int $print_count
 * @property string $source
 * @property int $data_used_bytes
 * @property int $uptime_used_seconds
 * @property-read Plan $plan
 */
#[Fillable(['team_id', 'plan_id', 'batch_id', 'code', 'password', 'status', 'router_user_id', 'sold_at', 'activated_at', 'expires_at', 'mac_address', 'printed_at', 'print_count', 'source', 'data_used_bytes', 'uptime_used_seconds'])]
class Voucher extends Model
{
    /** @use HasFactory<VoucherFactory> */
    use BelongsToTenant, HasFactory;

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return HasMany<SaleItem, $this> */
    public function saleItems(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    /** @return BelongsTo<VoucherBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(VoucherBatch::class, 'batch_id');
    }

    public function isUsable(): bool
    {
        return in_array($this->status, [VoucherStatus::Unused, VoucherStatus::Sold], true)
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => VoucherStatus::class,
            'sold_at' => 'datetime',
            'activated_at' => 'datetime',
            'expires_at' => 'datetime',
            'printed_at' => 'datetime',
            'print_count' => 'integer',
            'data_used_bytes' => 'integer',
            'uptime_used_seconds' => 'integer',
        ];
    }
}
