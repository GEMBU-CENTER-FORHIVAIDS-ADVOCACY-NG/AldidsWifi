<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\CashMovementType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $team_id
 * @property int $shift_id
 * @property CashMovementType $type
 * @property string $amount
 * @property string|null $reason
 * @property int|null $created_by
 */
#[Fillable(['team_id', 'shift_id', 'type', 'amount', 'reason', 'created_by'])]
class CashMovement extends Model
{
    use BelongsToTenant;

    /** @return BelongsTo<CashShift, $this> */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashShift::class, 'shift_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => CashMovementType::class,
            'amount' => 'decimal:2',
        ];
    }
}
