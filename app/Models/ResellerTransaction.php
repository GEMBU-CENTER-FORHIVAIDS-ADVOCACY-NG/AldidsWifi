<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\ResellerTransactionType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $team_id
 * @property int $reseller_id
 * @property ResellerTransactionType $type
 * @property string $amount
 * @property string|null $balance_after
 * @property string|null $reference
 * @property string|null $notes
 */
#[Fillable(['team_id', 'reseller_id', 'type', 'amount', 'balance_after', 'reference', 'notes'])]
class ResellerTransaction extends Model
{
    use BelongsToTenant;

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
            'type' => ResellerTransactionType::class,
            'amount' => 'decimal:2',
            'balance_after' => 'decimal:2',
        ];
    }
}
