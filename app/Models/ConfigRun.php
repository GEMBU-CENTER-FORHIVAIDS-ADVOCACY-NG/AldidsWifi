<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\ConfigRunType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $team_id
 * @property int $router_id
 * @property ConfigRunType $type
 * @property bool $dry_run
 * @property array<string, mixed>|null $diff
 * @property string|null $result
 * @property int|null $user_id
 */
#[Fillable(['team_id', 'router_id', 'type', 'dry_run', 'diff', 'result', 'user_id'])]
class ConfigRun extends Model
{
    use BelongsToTenant;

    /** @return BelongsTo<Router, $this> */
    public function router(): BelongsTo
    {
        return $this->belongsTo(Router::class);
    }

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
            'type' => ConfigRunType::class,
            'dry_run' => 'boolean',
            'diff' => 'array',
        ];
    }
}
