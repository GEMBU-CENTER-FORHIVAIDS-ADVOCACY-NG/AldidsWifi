<?php

namespace App\Concerns;

use App\Models\Team;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant (Team) scoping for tenant-owned models.
 *
 * - Global scope: when a TenantContext is set, queries are constrained
 *   to that tenant, so cross-tenant IDs resolve to 404.
 * - On create: team_id is filled from the TenantContext, falling back
 *   to the authenticated user's current team.
 *
 * @property int|null $team_id
 * @property-read Team|null $tenant
 */
trait BelongsToTenant
{
    protected static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            $tenantId = app(TenantContext::class)->id();

            if ($tenantId !== null) {
                $builder->where($builder->getModel()->getTable().'.team_id', $tenantId);
            }
        });

        static::creating(function (Model $model) {
            if (empty($model->getAttribute('team_id'))) {
                $model->setAttribute(
                    'team_id',
                    app(TenantContext::class)->id() ?? request()->user()?->current_team_id
                );
            }
        });
    }

    /**
     * The tenant (team) this model belongs to.
     *
     * @return BelongsTo<Team, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'team_id');
    }

    /**
     * Alias of tenant() — factories' ->for($team) guess this name.
     *
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->tenant();
    }

    /**
     * Scope to a specific tenant regardless of the current context.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForTenant(Builder $query, Team|int $tenant): Builder
    {
        return $query->where($query->getModel()->getTable().'.team_id', $tenant instanceof Team ? $tenant->id : $tenant);
    }

    /**
     * Disable the tenant global scope (platform/cross-tenant reads).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithoutTenantScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope('tenant');
    }
}
