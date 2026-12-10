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
 * @property int|null $batch_id
 * @property int|null $sale_id
 * @property int|null $template_id
 * @property int|null $user_id
 * @property int $voucher_count
 * @property Carbon|null $printed_at
 */
#[Fillable(['team_id', 'batch_id', 'sale_id', 'template_id', 'user_id', 'voucher_count', 'printed_at'])]
class PrintJob extends Model
{
    use BelongsToTenant;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'voucher_count' => 'integer',
            'printed_at' => 'datetime',
        ];
    }
}
