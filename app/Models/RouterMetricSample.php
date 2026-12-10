<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use Database\Factories\RouterMetricSampleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One minute-granularity load sample from the health-check job
 * (CPU %, memory %, cumulative ethernet counters).
 *
 * @property int $id
 * @property int $team_id
 * @property int $router_id
 * @property int|null $cpu_load
 * @property string|null $memory_used_pct
 * @property int|null $memory_total
 * @property int|null $memory_free
 * @property int|null $rx_bytes
 * @property int|null $tx_bytes
 * @property Carbon|null $sampled_at
 */
#[Fillable(['team_id', 'router_id', 'cpu_load', 'memory_used_pct', 'memory_total', 'memory_free', 'rx_bytes', 'tx_bytes', 'sampled_at'])]
class RouterMetricSample extends Model
{
    /** @use HasFactory<RouterMetricSampleFactory> */
    use BelongsToTenant, HasFactory;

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
            'cpu_load' => 'integer',
            'memory_used_pct' => 'decimal:2',
            'memory_total' => 'integer',
            'memory_free' => 'integer',
            'rx_bytes' => 'integer',
            'tx_bytes' => 'integer',
            'sampled_at' => 'datetime',
        ];
    }
}
