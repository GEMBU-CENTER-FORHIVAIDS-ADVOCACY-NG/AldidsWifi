<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use Database\Factories\VoucherBatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $team_id
 * @property int $plan_id
 * @property int $quantity
 * @property string|null $prefix
 * @property int $code_length
 * @property int $created_by
 * @property int $printed_count
 * @property-read Plan $plan
 * @property-read Collection<int, Voucher> $vouchers
 */
#[Fillable(['team_id', 'plan_id', 'quantity', 'prefix', 'code_length', 'created_by', 'printed_count'])]
class VoucherBatch extends Model
{
    /** @use HasFactory<VoucherBatchFactory> */
    use BelongsToTenant, HasFactory;

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<Voucher, $this> */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class, 'batch_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'code_length' => 'integer',
            'printed_count' => 'integer',
        ];
    }
}
