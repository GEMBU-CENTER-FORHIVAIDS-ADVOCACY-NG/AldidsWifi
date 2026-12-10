<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\ConfigComponentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $team_id
 * @property int $router_id
 * @property string $key
 * @property array<string, mixed>|null $desired
 * @property ConfigComponentStatus $status
 * @property Carbon|null $last_checked_at
 * @property string|null $last_error
 */
#[Fillable(['team_id', 'router_id', 'key', 'desired', 'status', 'last_checked_at', 'last_error'])]
class ConfigComponent extends Model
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
            'desired' => 'array',
            'status' => ConfigComponentStatus::class,
            'last_checked_at' => 'datetime',
        ];
    }
}
