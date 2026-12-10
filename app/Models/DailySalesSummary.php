<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $team_id
 * @property Carbon $date
 * @property string|null $channel
 * @property string|null $method
 * @property int|null $plan_id
 * @property int $qty
 * @property string $gross
 * @property string $discounts
 * @property string $tax
 * @property string $fees
 * @property string $net
 */
#[Fillable(['team_id', 'date', 'channel', 'method', 'plan_id', 'qty', 'gross', 'discounts', 'tax', 'fees', 'net'])]
class DailySalesSummary extends Model
{
    use BelongsToTenant;

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'qty' => 'integer',
            'gross' => 'decimal:2',
            'discounts' => 'decimal:2',
            'tax' => 'decimal:2',
            'fees' => 'decimal:2',
            'net' => 'decimal:2',
        ];
    }
}
