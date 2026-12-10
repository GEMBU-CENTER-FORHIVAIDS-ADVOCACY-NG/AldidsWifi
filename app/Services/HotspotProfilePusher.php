<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\Router;
use App\Router\RouterClient;
use App\Router\RouterClientFactory;
use App\Support\RateLimitBuilder;
use Illuminate\Support\Facades\Log;

/**
 * Pushes a single plan's hotspot user profile to the router on
 * plan create/update (best-effort: failures are logged, never
 * block the plan save). Unmanaged existing profiles are left
 * untouched (conflict), matching the applier's safety policy.
 */
class HotspotProfilePusher
{
    public function __construct(
        protected RouterClientFactory $factory,
        protected RateLimitBuilder $rateLimits,
    ) {}

    public function push(Plan $plan, ?RouterClient $client = null): bool
    {
        $router = Router::query()->where('team_id', $plan->team_id)->first();

        if (! $router) {
            return false;
        }

        try {
            $client ??= $this->factory->make($router);
        } catch (\Throwable $e) {
            Log::warning('Hotspot profile push: router client unavailable', ['plan_id' => $plan->id, 'error' => $e->getMessage()]);

            return false;
        }

        $desired = array_filter([
            'name' => $plan->router_profile_name,
            'shared-users' => $plan->shared_users > 1 ? (string) $plan->shared_users : null,
            'session-timeout' => $plan->duration_minutes ? $this->rateLimits->duration((int) $plan->duration_minutes) : null,
            'rate-limit' => $this->rateLimits->forPlan($plan),
            'comment' => 'managed-by:aldidswifi',
        ], fn ($value) => $value !== null);

        try {
            $rows = $client->get('/ip/hotspot/user-profile');
            $existing = collect(is_array($rows) ? $rows : [])
                ->first(fn ($row) => is_array($row) && ($row['name'] ?? null) === $plan->router_profile_name);

            if ($existing === null) {
                $client->post('/ip/hotspot/user-profile', $desired);

                return true;
            }

            if (($existing['comment'] ?? null) !== 'managed-by:aldidswifi') {
                Log::warning('Hotspot profile push skipped: existing unmanaged profile', [
                    'plan_id' => $plan->id,
                    'profile' => $plan->router_profile_name,
                ]);

                return false;
            }

            $id = $existing['.id'] ?? null;
            $client->put($id ? '/ip/hotspot/user-profile/'.$id : '/ip/hotspot/user-profile', $desired);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Hotspot profile push failed', [
                'plan_id' => $plan->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
