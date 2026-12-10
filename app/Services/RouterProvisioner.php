<?php

namespace App\Services;

use App\Jobs\ProvisionVoucherOnRouter;
use App\Models\Router;
use App\Models\Voucher;
use App\Router\RouterClient;
use App\Router\RouterClientFactory;
use App\Router\RouterException;
use App\Support\ActivityLogger;
use App\Support\RateLimitBuilder;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RouterProvisioner
{
    public function __construct(
        protected RouterClientFactory $factory,
        protected ActivityLogger $activity,
    ) {}

    /**
     * Push a sold voucher to the router as a login account.
     *
     * Two independent channels, either of which makes the voucher
     * usable depending on how the hotspot authenticates:
     *  - local hotspot user (/ip hotspot user) — skipped for
     *    Userman-source plans, whose profile names (e.g. "1GB") are
     *    User Manager packages, not local hotspot profiles;
     *  - User Manager user (RADIUS) — attempted whenever the router
     *    runs User Manager, regardless of the local result.
     *
     * Returns true when at least one channel succeeded. On total
     * failure a delayed retry job is queued (the voucher itself
     * remains valid in the app and on the customer's receipt).
     */
    public function provision(Voucher $voucher, bool $queueRetry = true): bool
    {
        $router = Router::query()->where('team_id', $voucher->team_id)->first();

        if (! $router || $router->isDisconnected()) {
            return false;
        }

        try {
            return Cache::lock($router->lockKey(), 60)->block(10, fn () => $this->provisionLocked($router, $voucher, $queueRetry));
        } catch (LockTimeoutException $e) {
            return $this->fail($voucher, new RouterException('Router is busy (another write in progress).'), $queueRetry);
        }
    }

    protected function provisionLocked(Router $router, Voucher $voucher, bool $queueRetry = true): bool
    {

        try {
            $client = $this->factory->make($router);
        } catch (RouterException $e) {
            return $this->fail($voucher, $e, $queueRetry);
        }

        $ok = false;

        if (($voucher->source ?? 'app') !== 'userman') {
            $ok = $this->provisionLocal($client, $voucher);
        }

        if ($this->provisionUserman($client, $voucher)) {
            $ok = true;
        }

        return $ok ?: $this->fail($voucher, new RouterException('No provisioning channel succeeded (local hotspot + User Manager).'), $queueRetry);
    }

    public function disable(Voucher $voucher, bool $queueRetry = true): bool
    {
        $router = Router::query()->where('team_id', $voucher->team_id)->first();

        if (! $router || $router->isDisconnected()) {
            return false;
        }

        try {
            return Cache::lock($router->lockKey(), 60)->block(10, fn () => $this->disableLocked($router, $voucher, $queueRetry));
        } catch (LockTimeoutException $e) {
            return $this->fail($voucher, new RouterException('Router is busy (another write in progress).'), $queueRetry, 'disable');
        }
    }

    protected function disableLocked(Router $router, Voucher $voucher, bool $queueRetry = true): bool
    {

        try {
            $client = $this->factory->make($router);
        } catch (RouterException $e) {
            return $this->fail($voucher, $e, $queueRetry, 'disable');
        }

        $ok = false;

        if (($voucher->source ?? 'app') !== 'userman') {
            try {
                $client->delete('/ip/hotspot/user?name='.$voucher->code);
                $ok = true;
            } catch (\Throwable $e) {
                Log::warning('Local hotspot disable failed', [
                    'voucher_id' => $voucher->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Userman removal is best-effort but counts as success when
        // the voucher only ever existed there.
        $this->disableUserman($client, $voucher);
        $ok = $ok || ($voucher->source ?? null) === 'userman';

        return $ok ?: $this->fail($voucher, new RouterException('No disable channel succeeded (local hotspot + User Manager).'), $queueRetry, 'disable');
    }

    /**
     * Create the local hotspot user with the plan's per-user limits
     * (limit-uptime / limit-bytes-total from duration_minutes /
     * data_limit_bytes). Pool-claimed imported users already exist
     * on the router — for those, set the limits on the existing
     * user instead of failing on the duplicate add.
     */
    protected function provisionLocal(RouterClient $client, Voucher $voucher): bool
    {
        $limits = $this->localUserLimits($voucher);

        try {
            $client->post('/ip/hotspot/user', array_merge([
                'name' => $voucher->code,
                'password' => $voucher->password ?: $voucher->code,
                'profile' => $voucher->plan->router_profile_name,
                'comment' => 'managed-by:aldidswifi',
            ], $limits));
            $voucher->update(['router_user_id' => $voucher->code]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Local hotspot provisioning failed', [
                'voucher_id' => $voucher->id,
                'error' => $e->getMessage(),
            ]);

            return $limits !== [] && $this->applyLocalLimits($client, $voucher, $limits);
        }
    }

    /**
     * Set per-user limits on an existing local hotspot user.
     * Also used to backfill limits onto already-provisioned users.
     *
     * @param  array<string, string>|null  $limits
     */
    public function applyLocalLimits(RouterClient $client, Voucher $voucher, ?array $limits = null): bool
    {
        $limits ??= $this->localUserLimits($voucher);

        if ($limits === []) {
            return false;
        }

        try {
            $users = $client->get('/ip/hotspot/user');
            if (! is_array($users)) {
                return false;
            }

            foreach ($users as $row) {
                if (is_array($row) && ($row['name'] ?? null) === $voucher->code && ! empty($row['.id'])) {
                    $client->put('/ip/hotspot/user/'.$row['.id'], $limits);
                    $voucher->update(['router_user_id' => $voucher->code]);

                    return true;
                }
            }

            return false;
        } catch (\Throwable $e) {
            Log::warning('Setting local hotspot user limits failed', [
                'voucher_id' => $voucher->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Extend a voucher by extra minutes: increases the local
     * hotspot user's limit-uptime on the router (best-effort).
     * The app-side expires_at remains the source of truth.
     */
    public function extendOnRouter(Voucher $voucher, int $addedMinutes): bool
    {
        $router = Router::query()->where('team_id', $voucher->team_id)->first();

        if (! $router) {
            return false;
        }

        try {
            return Cache::lock($router->lockKey(), 60)->block(10, fn () => $this->extendLocal($this->factory->make($router), $voucher, $addedMinutes));
        } catch (\Throwable $e) {
            Log::warning('Router extend failed', ['voucher_id' => $voucher->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    public function extendLocal(RouterClient $client, Voucher $voucher, int $addedMinutes): bool
    {
        try {
            $users = $client->get('/ip/hotspot/user');
            if (! is_array($users)) {
                return false;
            }

            foreach ($users as $row) {
                if (is_array($row) && ($row['name'] ?? null) === $voucher->code && ! empty($row['.id'])) {
                    $current = app(RateLimitBuilder::class)->parseDuration((string) ($row['limit-uptime'] ?? ''))
                        ?? (int) ($voucher->plan->duration_minutes ?? 0);
                    $newLimit = app(RateLimitBuilder::class)->duration($current + $addedMinutes);
                    $client->put('/ip/hotspot/user/'.$row['.id'], ['limit-uptime' => $newLimit]);

                    return true;
                }
            }

            return false;
        } catch (\Throwable $e) {
            Log::warning('Extending local hotspot user failed', [
                'voucher_id' => $voucher->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @return array<string, string>
     */
    protected function localUserLimits(Voucher $voucher): array
    {
        $limits = [];
        $plan = $voucher->plan;

        if ($plan->duration_minutes) {
            $limits['limit-uptime'] = app(RateLimitBuilder::class)->duration((int) $plan->duration_minutes);
        }

        if ($plan->data_limit_bytes) {
            $limits['limit-bytes-total'] = (string) $plan->data_limit_bytes;
        }

        return $limits;
    }

    protected function fail(Voucher $voucher, RouterException $e, bool $queueRetry, string $action = 'provision'): bool
    {
        Log::warning('Router provisioning failed, queueing retry', [
            'voucher_id' => $voucher->id,
            'action' => $action,
            'error' => $e->getMessage(),
        ]);

        if ($queueRetry) {
            ProvisionVoucherOnRouter::dispatch($voucher->team_id, $voucher->id, $action)->delay(now()->addMinutes(1));
        }

        return false;
    }

    /**
     * Create the user in User Manager (RADIUS) when the router runs
     * it — RADIUS hotspot profiles authenticate against User Manager.
     * Returns true when the user was created (or already exists);
     * false when there is no User Manager or creation failed.
     * Note: RouterOS v6 exposes no user→profile assignment over the
     * API, so the Userman user is created without a profile link.
     */
    protected function provisionUserman(RouterClient $client, Voucher $voucher): bool
    {
        try {
            $existing = $client->get('/tool/user-manager/user');
            if (! is_array($existing) || $existing === []) {
                return false; // No User Manager on this router.
            }

            $customer = 'admin';
            foreach ($existing as $row) {
                if (is_array($row) && ! empty($row['customer'])) {
                    $customer = (string) $row['customer'];
                    break;
                }
            }

            // Verified against RouterOS v6.49: user add takes
            // username+password+customer (unknown params trap).
            $client->post('/tool/user-manager/user', [
                'username' => $voucher->code,
                'password' => $voucher->password ?: $voucher->code,
                'customer' => $customer,
            ]);

            // Assign the Userman package profile when this voucher
            // belongs to a Userman plan. Best-effort: some RouterOS
            // builds (e.g. v6.49) expose no user-profile node over
            // the binary API — assignment then needs WebFig.
            $profile = $voucher->plan->router_profile_name ?? null;
            if (($voucher->source ?? null) === 'userman' && $profile && ! str_starts_with($profile, '__')) {
                $this->assignUsermanProfile($client, $voucher->code, $profile, $customer);
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('User Manager provisioning skipped/failed', [
                'voucher_id' => $voucher->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Attempt the standard Userman profile assignment command.
     * Returns false (logged) on builds without the user-profile node.
     */
    public function assignUsermanProfile(RouterClient $client, string $username, string $profile, string $customer = 'admin'): bool
    {
        try {
            $client->post('/tool/user-manager/user-profile', [
                'user' => $username,
                'profile' => $profile,
                'customer' => $customer,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('User Manager profile assignment unavailable/failed', [
                'username' => $username,
                'profile' => $profile,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    protected function disableUserman(RouterClient $client, Voucher $voucher): void
    {
        try {
            $users = $client->get('/tool/user-manager/user');
            if (! is_array($users)) {
                return;
            }

            foreach ($users as $row) {
                if (is_array($row) && ($row['username'] ?? null) === $voucher->code && ! empty($row['.id'])) {
                    $client->delete('/tool/user-manager/user/'.$row['.id']);
                    break;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('User Manager disable skipped/failed', [
                'voucher_id' => $voucher->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
