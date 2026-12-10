<?php

namespace App\Services;

use App\Enums\ConfigRunType;
use App\Enums\VoucherStatus;
use App\Models\ConfigRun;
use App\Models\Plan;
use App\Models\Router;
use App\Models\User;
use App\Models\Voucher;
use App\Router\RouterClient;
use App\Router\RouterClientFactory;
use App\Support\ActivityLogger;
use App\Support\RateLimitBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Adopts an already-configured router (existing hotspot profiles,
 * users, User Manager/RADIUS) into the app instead of overwriting it.
 *
 * - hotspot user profiles -> plans (inactive, price 0 until admin sets one)
 * - hotspot users -> vouchers (status inferred; active sessions -> active)
 *
 * Existing app rows are never duplicated or modified by an import.
 */
class RouterImportService
{
    public function __construct(
        protected RouterClientFactory $factory,
        protected ActivityLogger $activity,
        protected RateLimitBuilder $rateLimits,
    ) {}

    /**
     * @return array{plans_created: int, plans_skipped: int, vouchers_created: int, vouchers_skipped: int, userman_plans_created: int, userman_plans_skipped: int, userman_vouchers_created: int, userman_vouchers_skipped: int}
     */
    public function import(Router $router, ?User $actor = null, ?RouterClient $client = null): array
    {
        $client ??= $this->factory->make($router);

        $profiles = $this->rows($client, '/ip/hotspot/user-profile');
        $counts = [
            'plans_created' => 0,
            'plans_skipped' => 0,
            'vouchers_created' => 0,
            'vouchers_skipped' => 0,
            'userman_plans_created' => 0,
            'userman_plans_skipped' => 0,
            'userman_vouchers_created' => 0,
            'userman_vouchers_skipped' => 0,
        ];

        foreach ($profiles as $profile) {
            $name = $this->string($profile, 'name');
            if ($name === null || $name === 'default') {
                continue;
            }

            if ($this->ensurePlan($router, $profile)) {
                $counts['plans_created']++;
            } else {
                $counts['plans_skipped']++;
            }
        }

        $profileByName = collect($profiles)
            ->mapWithKeys(fn (array $row) => [$this->string($row, 'name') ?? '' => $row]);

        $activeNames = collect($this->rows($client, '/ip/hotspot/active'))
            ->map(fn (array $row) => $this->string($row, 'user'))
            ->filter()
            ->values();

        foreach ($this->rows($client, '/ip/hotspot/user') as $userRow) {
            if (($userRow['default'] ?? null) === 'true') {
                continue; // template pseudo-users (default, default-trial)
            }

            $code = $this->string($userRow, 'name');
            if ($code === null || $code === '') {
                continue;
            }

            $exists = Voucher::query()
                ->withoutGlobalScope('tenant')
                ->where('team_id', $router->team_id)
                ->where('code', $code)
                ->exists();

            if ($exists) {
                $counts['vouchers_skipped']++;

                continue;
            }

            $profileName = $this->string($userRow, 'profile') ?? 'default';
            $profileRow = $profileByName->get($profileName, ['name' => $profileName]);
            $this->ensurePlan($router, $profileRow);
            $plan = Plan::query()->withoutGlobalScope('tenant')
                ->where('team_id', $router->team_id)
                ->where('router_profile_name', $profileName)
                ->first();

            if (! $plan) {
                $counts['vouchers_skipped']++;

                continue;
            }

            $disabled = in_array(strtolower($this->string($userRow, 'disabled') ?? ''), ['yes', 'true'], true);
            $isActive = $activeNames->contains($code);

            Voucher::create([
                'team_id' => $router->team_id,
                'plan_id' => $plan->id,
                'batch_id' => null,
                'code' => $code,
                'password' => $this->string($userRow, 'password'),
                'status' => $disabled ? VoucherStatus::Disabled : ($isActive ? VoucherStatus::Active : VoucherStatus::Unused),
                'router_user_id' => $code,
                'activated_at' => $isActive ? now() : null,
                'expires_at' => $this->parseDate($userRow['expires'] ?? null),
                'mac_address' => $this->string($userRow, 'mac-address'),
                'source' => 'hotspot',
            ]);

            $counts['vouchers_created']++;
        }

        $counts = array_merge($counts, $this->importUserman($router, $client));

        ConfigRun::create([
            'team_id' => $router->team_id,
            'router_id' => $router->id,
            'type' => ConfigRunType::Sync,
            'dry_run' => false,
            'diff' => $counts,
            'result' => "Imported: {$counts['plans_created']} plan(s), {$counts['vouchers_created']} voucher(s).",
            'user_id' => $actor?->id,
        ]);

        $this->activity->log('router.imported', $router->tenant, $actor, $router, $counts);

        return $counts;
    }

    /**
     * Import User Manager (RADIUS) profiles as priced plans and its
     * users as vouchers. No-op (all zeros) on routers without User
     * Manager. Note: RouterOS v6 exposes no user→profile assignment
     * over the API, so imported users land on an "unassigned" plan
     * unless an assignment map is available.
     *
     * @return array{userman_plans_created: int, userman_plans_skipped: int, userman_vouchers_created: int, userman_vouchers_skipped: int}
     */
    protected function importUserman(Router $router, RouterClient $client): array
    {
        $counts = [
            'userman_plans_created' => 0,
            'userman_plans_skipped' => 0,
            'userman_vouchers_created' => 0,
            'userman_vouchers_skipped' => 0,
        ];

        $profiles = $this->rows($client, '/tool/user-manager/profile');

        if ($profiles === []) {
            return $counts;
        }

        foreach ($profiles as $profile) {
            if ($this->ensureUsermanPlan($router, $profile)) {
                $counts['userman_plans_created']++;
            } else {
                $counts['userman_plans_skipped']++;
            }
        }

        // Optional user→profile assignment (not exposed on v6.49 API).
        $assignments = collect($this->rows($client, '/tool/user-manager/user-profile'))
            ->mapWithKeys(fn (array $row) => [
                $this->string($row, 'user') ?? '' => $this->string($row, 'profile') ?? '',
            ]);

        foreach ($this->rows($client, '/tool/user-manager/user') as $userRow) {
            $code = $this->string($userRow, 'username');
            if ($code === null || $code === '') {
                continue;
            }

            $exists = Voucher::query()
                ->withoutGlobalScope('tenant')
                ->where('team_id', $router->team_id)
                ->where('code', $code)
                ->exists();

            if ($exists) {
                $counts['userman_vouchers_skipped']++;

                continue;
            }

            $profileName = $assignments->get($code);

            if ($profileName) {
                $profileRow = collect($profiles)->first(
                    fn (array $row) => $this->string($row, 'name') === $profileName,
                    ['name' => $profileName],
                );
                $this->ensureUsermanPlan($router, $profileRow);
            } else {
                if ($this->ensureUsermanPlan($router, [
                    'name' => '__userman_unassigned__',
                    'name-for-users' => 'User Manager (imported users)',
                    'price' => '0',
                ], fallback: true)) {
                    $counts['userman_plans_created']++;
                }
                $profileName = '__userman_unassigned__';
            }

            $plan = Plan::query()->withoutGlobalScope('tenant')
                ->where('team_id', $router->team_id)
                ->where('source', 'userman')
                ->where('router_profile_name', $profileName)
                ->first();

            if (! $plan) {
                $counts['userman_vouchers_skipped']++;

                continue;
            }

            $disabled = in_array(strtolower($this->string($userRow, 'disabled') ?? ''), ['yes', 'true'], true);
            $isActive = ($userRow['active'] ?? null) === 'true';
            $uptime = $this->string($userRow, 'uptime-used');
            $wasUsed = $uptime !== null && $uptime !== '' && $uptime !== '0s';

            Voucher::create([
                'team_id' => $router->team_id,
                'plan_id' => $plan->id,
                'batch_id' => null,
                'code' => $code,
                'password' => $this->string($userRow, 'password'),
                'status' => $disabled ? VoucherStatus::Disabled : ($isActive ? VoucherStatus::Active : ($wasUsed ? VoucherStatus::Sold : VoucherStatus::Unused)),
                'router_user_id' => $code,
                'activated_at' => $isActive ? now() : null,
                'source' => 'userman',
            ]);

            $counts['userman_vouchers_created']++;

            // Best-effort profile assignment (some RouterOS builds
            // expose no user-profile node over the API — see provisioner).
            if ($profileName !== '__userman_unassigned__') {
                try {
                    $client->post('/tool/user-manager/user-profile', [
                        'user' => $code,
                        'profile' => $profileName,
                        'customer' => $this->string($userRow, 'customer') ?? 'admin',
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('Userman profile assignment on import unavailable/failed', [
                        'username' => $code,
                        'profile' => $profileName,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    protected function ensureUsermanPlan(Router $router, array $profile, bool $fallback = false): bool
    {
        $name = $this->string($profile, 'name');
        if ($name === null || $name === '') {
            return false;
        }

        $existing = Plan::query()->withoutGlobalScope('tenant')
            ->where('team_id', $router->team_id)
            ->where('source', 'userman')
            ->where('router_profile_name', $name)
            ->first();

        if ($existing) {
            $this->refreshUsermanPlan($existing, $profile);

            return false;
        }

        $price = (float) ($this->string($profile, 'price') ?? 0);
        $validityMinutes = $this->rateLimits->parseDuration($this->string($profile, 'validity') ?? '');
        $sharedRaw = $this->string($profile, 'override-shared-users');
        $label = $this->string($profile, 'name-for-users') ?? $name;

        Plan::create([
            'team_id' => $router->team_id,
            'name' => $label,
            'price' => $price,
            'currency' => $router->tenant->currency ?? 'NGN',
            'duration_minutes' => null,
            'data_limit_bytes' => $this->dataLimitFromName($label),
            'rate_limit' => null,
            'shared_users' => $sharedRaw !== null && is_numeric($sharedRaw) ? max(1, (int) $sharedRaw) : 1,
            'validity_days' => $validityMinutes !== null ? (int) ceil($validityMinutes / 1440) : null,
            'router_profile_name' => $name,
            'active' => $price > 0 && ! $fallback,
            'sort' => 0,
            'source' => 'userman',
        ]);

        return true;
    }

    /**
     * Re-sync router-owned fields (rate limit, session duration,
     * shared users) onto an existing imported plan. Router wins for
     * these; app-side fields (name, price, active) are untouched.
     *
     * @param  array<string, mixed>  $profile
     */
    protected function refreshHotspotPlan(Plan $plan, array $profile): void
    {
        $updates = [];

        $rateLimit = $this->string($profile, 'rate-limit');
        if ($rateLimit !== null && $rateLimit !== '') {
            $updates['rate_limit'] = $rateLimit;
        }

        $duration = $this->rateLimits->parseDuration($this->string($profile, 'session-timeout') ?? '');
        if ($duration !== null) {
            $updates['duration_minutes'] = $duration;
        }

        $shared = $this->string($profile, 'shared-users');
        if ($shared !== null && is_numeric($shared)) {
            $updates['shared_users'] = max(1, (int) $shared);
        }

        if ($updates !== []) {
            $plan->update($updates);
        }
    }

    /**
     * Re-sync Userman-owned fields (price, validity, shared, data
     * limit) onto an existing imported plan.
     *
     * @param  array<string, mixed>  $profile
     */
    protected function refreshUsermanPlan(Plan $plan, array $profile): void
    {
        $updates = [];

        $price = $this->string($profile, 'price');
        if ($price !== null && is_numeric($price)) {
            $updates['price'] = (float) $price;
        }

        $validityMinutes = $this->rateLimits->parseDuration($this->string($profile, 'validity') ?? '');
        if ($validityMinutes !== null) {
            $updates['validity_days'] = (int) ceil($validityMinutes / 1440);
        }

        $shared = $this->string($profile, 'override-shared-users');
        if ($shared !== null && is_numeric($shared)) {
            $updates['shared_users'] = max(1, (int) $shared);
        }

        $dataLimit = $this->dataLimitFromName($this->string($profile, 'name-for-users') ?? $this->string($profile, 'name') ?? '');
        if ($dataLimit !== null) {
            $updates['data_limit_bytes'] = $dataLimit;
        }

        if ($updates !== []) {
            $plan->update($updates);
        }
    }

    protected function dataLimitFromName(string $label): ?int
    {
        if (preg_match('/(\d+(?:\.\d+)?)\s*(tb|gb|mb)/i', $label, $m)) {
            $unit = strtoupper($m[2]);

            return (int) round(((float) $m[1]) * match ($unit) {
                'TB' => 1099511627776,
                'GB' => 1073741824,
                default => 1048576,
            });
        }

        return null;
    }

    /**
     * Create the plan for a hotspot user profile if missing.
     * Returns true when a new plan was created.
     *
     * @param  array<string, mixed>  $profile
     */
    protected function ensurePlan(Router $router, array $profile): bool
    {
        $name = $this->string($profile, 'name');
        if ($name === null || $name === '') {
            return false;
        }

        $existing = Plan::query()->withoutGlobalScope('tenant')
            ->where('team_id', $router->team_id)
            ->where('source', 'hotspot')
            ->where('router_profile_name', $name)
            ->first()
            // Legacy rows imported before source tracking.
            ?? Plan::query()->withoutGlobalScope('tenant')
                ->where('team_id', $router->team_id)
                ->where('router_profile_name', $name)
                ->first();

        if ($existing) {
            $this->refreshHotspotPlan($existing, $profile);

            return false;
        }

        $rateLimit = $this->string($profile, 'rate-limit');

        Plan::create([
            'team_id' => $router->team_id,
            'name' => $name,
            'price' => 0,
            'currency' => $router->tenant->currency ?? 'NGN',
            'duration_minutes' => $this->rateLimits->parseDuration($this->string($profile, 'session-timeout') ?? ''),
            'data_limit_bytes' => null,
            'rate_limit' => $rateLimit !== null && $rateLimit !== '' ? $rateLimit : null,
            'shared_users' => max(1, (int) ($this->string($profile, 'shared-users') ?? 1)),
            'validity_days' => null,
            'router_profile_name' => $name,
            // Imported plans need a price set by the admin before selling.
            'active' => false,
            'sort' => 0,
            'source' => 'hotspot',
        ]);

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function rows(RouterClient $client, string $path): array
    {
        try {
            $result = $client->get($path);
        } catch (\Throwable) {
            return [];
        }

        if (! is_array($result)) {
            return [];
        }

        // Single-object replies come back as an assoc row.
        if ($result !== [] && ! array_is_list($result)) {
            return [$result];
        }

        return array_values(array_filter($result, 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function string(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_scalar($value) && $value !== '' ? (string) $value : null;
    }

    protected function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
