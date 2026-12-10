<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Peak active-session count observed within an hour bucket,
 * recorded by session sync (feeds peak-hours analytics).
 *
 * @property int $id
 * @property int $team_id
 * @property int $router_id
 * @property Carbon|null $hour
 * @property int $active_count
 */
#[Fillable(['team_id', 'router_id', 'hour', 'active_count'])]
class HourlyActiveSession extends Model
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
        return [
            'hour' => 'datetime',
            'active_count' => 'integer',
        ];
    }
}
