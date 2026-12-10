<?php

namespace App\Support;

use App\Models\Team;
use Closure;

/**
 * Holds the "current tenant" (Team) for the current request/job.
 *
 * Set from the {current_team} route (admin), the portal slug (public),
 * or explicitly by jobs/commands for each tenant they process. When no
 * tenant is set (platform console, cross-tenant commands) tenant-owned
 * queries are unscoped.
 */
class TenantContext
{
    protected ?Team $team = null;

    public function set(?Team $team): void
    {
        $this->team = $team;
    }

    public function clear(): void
    {
        $this->team = null;
    }

    public function team(): ?Team
    {
        return $this->team;
    }

    public function id(): ?int
    {
        return $this->team?->id;
    }

    /**
     * Run a callback scoped to the given tenant, restoring the previous
     * tenant afterwards. Used by scheduler loops over all tenants.
     */
    public function run(Team $team, Closure $callback): mixed
    {
        $previous = $this->team;
        $this->team = $team;

        try {
            return $callback($team);
        } finally {
            $this->team = $previous;
        }
    }
}
