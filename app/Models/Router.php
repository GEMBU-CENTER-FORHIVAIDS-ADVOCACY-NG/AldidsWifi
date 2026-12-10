<?php

namespace App\Models;

use App\Concerns\BelongsToTenant;
use App\Enums\RouterDriver;
use App\Enums\RouterStatus;
use Database\Factories\RouterFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One router per tenant (unique team_id). Password is encrypted at rest.
 *
 * @property int $id
 * @property int $team_id
 * @property string|null $name
 * @property string $host
 * @property int $port
 * @property RouterDriver $driver
 * @property string $username
 * @property string $password
 * @property bool $use_ssl
 * @property string|null $cert_fingerprint
 * @property string|null $version
 * @property string|null $identity
 * @property string|null $hotspot_dns_name
 * @property RouterStatus $status
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $disconnected_at
 */
#[Fillable(['team_id', 'name', 'host', 'port', 'driver', 'username', 'password', 'use_ssl', 'cert_fingerprint', 'version', 'identity', 'hotspot_dns_name', 'status', 'last_seen_at', 'disconnected_at'])]
class Router extends Model
{
    /** @use HasFactory<RouterFactory> */
    use BelongsToTenant, HasFactory;

    /** @return HasMany<RouterSnapshot, $this> */
    public function snapshots(): HasMany
    {
        return $this->hasMany(RouterSnapshot::class);
    }

    /** @return HasMany<ConfigComponent, $this> */
    public function configComponents(): HasMany
    {
        return $this->hasMany(ConfigComponent::class);
    }

    /** @return HasMany<ConfigRun, $this> */
    public function configRuns(): HasMany
    {
        return $this->hasMany(ConfigRun::class);
    }

    public function isOnline(): bool
    {
        return $this->status === RouterStatus::Online;
    }

    /**
     * Administratively disconnected: credentials/history are kept,
     * but health checks, sync, drift scans and provisioning pause
     * until reconnected. The MikroTik itself is never written to.
     */
    public function isDisconnected(): bool
    {
        return $this->disconnected_at !== null;
    }

    /**
     * Cache lock key serialising writes to this router (provisioning,
     * disabling, config applies) so two jobs never write concurrently.
     */
    public function lockKey(): string
    {
        return "router-write-{$this->id}";
    }

    /**
     * Base URL for the RouterOS REST API.
     */
    public function baseUrl(): string
    {
        $scheme = $this->use_ssl ? 'https' : 'http';

        return "{$scheme}://{$this->host}:{$this->port}/rest";
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'password' => 'encrypted',
            'use_ssl' => 'boolean',
            'driver' => RouterDriver::class,
            'status' => RouterStatus::class,
            'last_seen_at' => 'datetime',
            'disconnected_at' => 'datetime',
        ];
    }
}
