<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $team_id
 * @property string $category
 * @property string $amount
 * @property Carbon $date
 * @property string|null $notes
 * @property int|null $created_by
 */
#[Fillable(['team_id', 'category', 'amount', 'date', 'notes', 'created_by'])]
class Expense extends Model
{
    use BelongsToTenant;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'date' => 'date',
        ];
    }
}
