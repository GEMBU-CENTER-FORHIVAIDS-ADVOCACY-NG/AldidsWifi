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
 * @property int $router_id
 * @property string $type
 * @property string $payload
 * @property Carbon|null $taken_at
 */
#[Fillable(['team_id', 'router_id', 'type', 'payload', 'taken_at'])]
class RouterSnapshot extends Model
{
    use BelongsToTenant;

    /** @return BelongsTo<Router, $this> */
    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['taken_at' => 'datetime'];
    }
}
