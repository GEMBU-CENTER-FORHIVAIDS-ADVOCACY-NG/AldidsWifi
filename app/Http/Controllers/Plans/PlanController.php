<?php

namespace App\Http\Controllers\Plans;

use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Router;
use App\Models\Team;
use App\Services\HotspotProfilePusher;
use App\Support\ActivityLogger;
use App\Support\RateLimitBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PlanController extends Controller
{
    public function index(Request $request): Response
    {
        $team = $this->routeTeam($request);

        $plans = Plan::query()
            ->where('team_id', $team->id)
            ->orderBy('sort')
            ->orderBy('name')
            ->get()
            ->map(fn (Plan $plan) => [
                'id' => $plan->id,
                'name' => $plan->name,
                'price' => $plan->price,
                'currency' => $plan->currency ?? $team->currency,
                'durationMinutes' => $plan->duration_minutes,
                'dataLimitBytes' => $plan->data_limit_bytes,
                'rateLimit' => $plan->rate_limit,
                'sharedUsers' => $plan->shared_users,
                'validityDays' => $plan->validity_days,
                'routerProfileName' => $plan->router_profile_name,
                'active' => $plan->active,
                'sort' => $plan->sort,
                'source' => $plan->source,
                'unusedVouchers' => $plan->vouchers()->where('status', 'unused')->count(),
            ]);

        return Inertia::render('plans/index', [
            'plans' => $plans,
            'canManage' => $request->user()->hasTeamPermission($team, TeamPermission::PlansManage),
        ]);
    }

    public function store(Request $request, ActivityLogger $activity, HotspotProfilePusher $pusher): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::PlansManage);
        $data = $this->validated($request, $team);

        $plan = Plan::create(array_merge($data, [
            'team_id' => $team->id,
            'router_profile_name' => $data['router_profile_name'] ?: Str::slug($data['name']).'-profile',
        ]));

        $activity->log('plan.created', $team, $request->user(), $plan);

        return back()->with('success', 'Plan created.'.$this->pushSuffix($plan, $pusher));
    }

    public function update(Request $request, Team $current_team, Plan $plan, ActivityLogger $activity, HotspotProfilePusher $pusher): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($plan, $team);
        $this->ensurePermission($request, $team, TeamPermission::PlansManage);
        $data = $this->validated($request, $team, $plan->id);
        $data['router_profile_name'] = $data['router_profile_name'] ?: $plan->router_profile_name;

        $plan->update($data);
        $activity->log('plan.updated', $team, $request->user(), $plan);

        return back()->with('success', 'Plan updated.'.$this->pushSuffix($plan, $pusher));
    }

    public function destroy(Request $request, Team $current_team, Plan $plan): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($plan, $team);
        $this->ensurePermission($request, $team, TeamPermission::PlansManage);

        $plan->update(['active' => false]);

        return back()->with('success', 'Plan deactivated.');
    }

    protected function pushSuffix(Plan $plan, HotspotProfilePusher $pusher): string
    {
        if (! Router::query()->where('team_id', $plan->team_id)->exists()) {
            return '';
        }

        return $pusher->push($plan)
            ? ' Router profile synced.'
            : ' Router profile push failed — run Dry-run apply on the Router page.';
    }

    /**
     * @return array<string, mixed>
     */
    protected function validated(Request $request, Team $team, ?int $ignoreId = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'price' => ['required', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'duration_minutes' => ['nullable', 'integer', 'min:0', 'max:525600'], // max 1 year
            'data_limit_mb' => ['nullable', 'numeric', 'min:0', 'max:1048576'], // max 1 TiB, in MB to prevent byte-sized values
            'upload_rate' => ['nullable', 'string', 'max:20'],
            'download_rate' => ['nullable', 'string', 'max:20'],
            'rate_limit' => ['nullable', 'string', 'max:40'],
            'shared_users' => ['nullable', 'integer', 'min:1', 'max:100'],
            'validity_days' => ['nullable', 'integer', 'min:0'],
            'router_profile_name' => ['nullable', 'string', 'max:120'],
            'active' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'integer', 'min:0'],
        ]);

        $builder = app(RateLimitBuilder::class);
        $rateLimit = $data['rate_limit'] ?? null;

        if (! $rateLimit && (! empty($data['upload_rate']) || ! empty($data['download_rate']))) {
            $upload = ! empty($data['upload_rate']) ? $builder->parse($data['upload_rate']) : null;
            $download = ! empty($data['download_rate']) ? $builder->parse($data['download_rate']) : null;

            if ((! empty($data['upload_rate']) && $upload === null) || (! empty($data['download_rate']) && $download === null)) {
                throw ValidationException::withMessages([
                    'upload_rate' => 'Rates must look like 512K, 1M or 5M (e.g. upload 512K, download 1M).',
                ]);
            }

            $rateLimit = $builder->build($upload, $download);
        }

        return [
            'name' => $data['name'],
            'price' => round((float) $data['price'], 2),
            'currency' => strtoupper($data['currency'] ?? $team->currency),
            'duration_minutes' => $data['duration_minutes'] ?? null,
            'data_limit_bytes' => isset($data['data_limit_mb']) ? (int) round(((float) $data['data_limit_mb']) * 1048576) : null,
            'rate_limit' => $rateLimit,
            'shared_users' => $data['shared_users'] ?? 1,
            'validity_days' => $data['validity_days'] ?? null,
            'router_profile_name' => $data['router_profile_name'] ?? null,
            'active' => $data['active'] ?? true,
            'sort' => $data['sort'] ?? 0,
        ];
    }
}
