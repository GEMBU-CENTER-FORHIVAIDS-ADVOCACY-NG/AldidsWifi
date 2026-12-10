<?php

namespace App\Http\Controllers;

use App\Enums\TeamPermission;
use App\Models\Team;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * Scoped-binding guard: a bound tenant-owned model from another
     * tenant is a 404, never a leak. (Implicit binding resolves before
     * TenantContext is set, so this check is load-bearing.)
     */
    protected function ensureBelongsToTenant(Model $model, Team $team): void
    {
        abort_unless(($model->getAttribute('team_id') ?? null) === $team->id, 404);
    }

    protected function ensurePermission(Request $request, Team $team, TeamPermission $permission): void
    {
        abort_unless($request->user()?->hasTeamPermission($team, $permission), 403);
    }

    protected function routeTeam(Request $request): Team
    {
        $team = $request->route('current_team');

        return $team instanceof Team ? $team : Team::where('slug', $team)->firstOrFail();
    }
}
