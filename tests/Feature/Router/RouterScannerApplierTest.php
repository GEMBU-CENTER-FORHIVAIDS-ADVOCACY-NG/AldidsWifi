<?php

use App\Enums\VoucherStatus;
use App\Models\ConfigComponent;
use App\Models\Plan;
use App\Models\Router;
use App\Models\Voucher;
use App\Router\BinaryApiDriver;
use App\Router\FakeRouterClient;
use App\Router\RouterClient;
use App\Router\RouterClientFactory;
use App\Router\RouterException;
use App\Services\BootstrapSnippetService;
use App\Services\RouterConfigApplier;
use App\Services\RouterImportService;
use App\Services\RouterProvisioner;
use App\Services\RouterScanner;
use App\Services\RouterSessionSyncService;
use App\Support\ActivityLogger;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;

function routerTeam(): array
{
    [$team, $user] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $router = Router::factory()->for($team)->create(['driver' => 'fake']);
    Plan::factory()->for($team)->create(['name' => 'Hourly', 'router_profile_name' => 'hourly-profile']);

    return [$team, $user, $router];
}

test('scanner reports missing and drifted components on a fresh router', function () {
    [, $user, $router] = routerTeam();
    $fake = new FakeRouterClient;

    $run = app(RouterScanner::class)->scan($router, $user, $fake);

    expect($run->type->value)->toBe('scan')
        ->and($run->diff['services']['status'])->toBe('missing')
        ->and($run->diff['dns']['status'])->toBe('drifted')
        ->and($run->diff['ip-pool']['status'])->toBe('missing')
        ->and(ConfigComponent::query()->where('router_id', $router->id)->count())->toBeGreaterThan(5);
});

test('dry run apply writes nothing to the router', function () {
    [, $user, $router] = routerTeam();
    $fake = new FakeRouterClient;

    $result = app(RouterConfigApplier::class)->apply($router, $user, [], dryRun: true, client: $fake);

    $posts = collect($fake->calls)->where('method', 'POST');

    expect($result['dry_run'])->toBeTrue()
        ->and($result['applied'])->toBeEmpty()
        ->and($posts)->toBeEmpty()
        ->and($result['diff']['ip-pool'])->not->toBeEmpty();
});

test('apply creates pool profiles and walled garden, then is idempotent', function () {
    [, $user, $router] = routerTeam();
    $fake = new FakeRouterClient;
    $applier = app(RouterConfigApplier::class);

    $first = $applier->apply($router, $user, [], dryRun: false, client: $fake);

    expect($first['applied'])->not->toBeEmpty()
        ->and(collect($fake->raw()['/ip/pool'])->pluck('name'))->toContain('hotspot-pool')
        ->and(collect($fake->raw()['/ip/hotspot/user-profile'])->pluck('name'))->toContain('hourly-profile')
        ->and(collect($fake->raw()['/ip/hotspot/walled-garden'])->pluck('dst-host'))->toContain('*.paystack.co');

    // A snapshot was taken before writing.
    expect($router->snapshots()->where('type', 'export')->exists())->toBeTrue();

    $second = $applier->apply($router, $user, [], dryRun: false, client: $fake);

    expect($second['applied'])->toBeEmpty();
});

test('scanner detects radius and user-manager when present', function () {
    [, $user, $router] = routerTeam();
    $fake = new FakeRouterClient([
        '/radius' => [['address' => '10.0.0.1', 'service' => 'hotspot']],
        '/tool/user-manager/user' => [['name' => 'ada'], ['name' => 'bola']],
    ]);

    $run = app(RouterScanner::class)->scan($router, $user, $fake);

    expect($run->diff['radius']['status'])->toBe('ok')
        ->and($run->diff['user-manager']['status'])->toBe('ok');
});

test('import adopts existing hotspot profiles and users without overwriting', function () {
    [$team, $user, $router] = routerTeam();
    $fake = new FakeRouterClient([
        '/ip/hotspot/user-profile' => [
            ['name' => 'default', 'shared-users' => '1'],
            ['name' => '1 - Light user', 'rate-limit' => '512K/512K', 'shared-users' => '1', 'session-timeout' => '2h'],
            ['name' => '2 - Power User', 'rate-limit' => '1024K/1024K', 'shared-users' => '2'],
        ],
        '/ip/hotspot/user' => [
            ['name' => 'default-trial', 'default' => 'true'],
            ['name' => 'LIGHT001', 'profile' => '1 - Light user', 'password' => 'pw1'],
            ['name' => 'POWER001', 'profile' => '2 - Power User', 'disabled' => 'yes'],
            ['name' => 'ACTIVE001', 'profile' => '2 - Power User'],
        ],
        '/ip/hotspot/active' => [
            ['user' => 'ACTIVE001', 'server' => 'hotspot1'],
        ],
    ]);

    $counts = app(RouterImportService::class)->import($router, $user, $fake);

    expect($counts['plans_created'])->toBe(2)
        ->and($counts['vouchers_created'])->toBe(3);

    $this->assertDatabaseHas('plans', [
        'team_id' => $team->id,
        'name' => '1 - Light user',
        'router_profile_name' => '1 - Light user',
        'rate_limit' => '512K/512K',
        'duration_minutes' => 120,
        'active' => false,
    ]);
    $this->assertDatabaseHas('vouchers', [
        'team_id' => $team->id,
        'code' => 'LIGHT001',
        'status' => 'unused',
    ]);
    $this->assertDatabaseHas('vouchers', [
        'team_id' => $team->id,
        'code' => 'POWER001',
        'status' => 'disabled',
    ]);
    $this->assertDatabaseHas('vouchers', [
        'team_id' => $team->id,
        'code' => 'ACTIVE001',
        'status' => 'active',
    ]);

    // Second import is a no-op (no duplicates).
    $again = app(RouterImportService::class)->import($router, $user, $fake);
    expect($again['plans_created'])->toBe(0)
        ->and($again['vouchers_created'])->toBe(0)
        ->and($again['vouchers_skipped'])->toBe(3);

    // Re-import re-syncs router-owned fields (rate limit) onto existing plans.
    $changed = new FakeRouterClient([
        '/ip/hotspot/user-profile' => [
            ['name' => '1 - Light user', 'rate-limit' => '256K/256K', 'shared-users' => '1'],
        ],
    ]);
    app(RouterImportService::class)->import($router, $user, $changed);

    $this->assertDatabaseHas('plans', [
        'team_id' => $team->id,
        'router_profile_name' => '1 - Light user',
        'rate_limit' => '256K/256K',
    ]);
});

test('apply flags unmanaged existing profiles as conflicts instead of overwriting', function () {
    [, $user, $router] = routerTeam();
    Plan::factory()->for($router->tenant)->create([
        'name' => 'Hourly',
        'router_profile_name' => 'hourly-profile',
        'rate_limit' => '9M/9M',
        'active' => true,
    ]);
    $fake = new FakeRouterClient([
        '/ip/hotspot/user-profile' => [
            ['name' => 'hourly-profile', 'rate-limit' => '512K/512K', 'comment' => 'operator-owned'],
        ],
    ]);

    $result = app(RouterConfigApplier::class)->apply($router, $user, [], dryRun: false, client: $fake);

    $profileDiff = collect($result['diff']['hotspot-user-profiles'] ?? []);
    expect($profileDiff->contains('action', 'conflict'))->toBeTrue()
        ->and(collect($fake->raw()['/ip/hotspot/user-profile'])[0]['rate-limit'])->toBe('512K/512K');
});

test('import adopts user-manager profiles and users', function () {
    [$team, $user, $router] = routerTeam();
    $fake = new FakeRouterClient([
        '/tool/user-manager/profile' => [
            ['name' => '1GB', 'name-for-users' => '1GB', 'price' => '500', 'validity' => '4w2d', 'override-shared-users' => '2'],
            ['name' => '24hrs Unlimited', 'name-for-users' => '24hrs Unlimited', 'price' => '1000', 'validity' => '1d', 'override-shared-users' => '3'],
        ],
        '/tool/user-manager/user' => [
            ['username' => 'UMACTIVE', 'password' => 'secret1', 'customer' => 'admin', 'active' => 'true', 'uptime-used' => '1h', 'disabled' => 'false'],
            ['username' => 'UMDISABLED', 'password' => 'secret2', 'customer' => 'admin', 'active' => 'false', 'uptime-used' => '0s', 'disabled' => 'true'],
            ['username' => 'UMUSED', 'password' => 'secret3', 'customer' => 'admin', 'active' => 'false', 'uptime-used' => '2h', 'disabled' => 'false'],
        ],
    ]);

    $counts = app(RouterImportService::class)->import($router, $user, $fake);

    expect($counts['userman_plans_created'])->toBe(3) // 2 profiles + unassigned fallback
        ->and($counts['userman_vouchers_created'])->toBe(3);

    $this->assertDatabaseHas('plans', [
        'team_id' => $team->id,
        'name' => '1GB',
        'price' => '500.00',
        'source' => 'userman',
        'validity_days' => 30,
        'data_limit_bytes' => 1073741824,
        'active' => true,
    ]);
    $this->assertDatabaseHas('vouchers', [
        'team_id' => $team->id,
        'code' => 'UMACTIVE',
        'status' => 'active',
        'source' => 'userman',
    ]);
    $this->assertDatabaseHas('vouchers', [
        'team_id' => $team->id,
        'code' => 'UMDISABLED',
        'status' => 'disabled',
        'source' => 'userman',
    ]);
    $this->assertDatabaseHas('vouchers', [
        'team_id' => $team->id,
        'code' => 'UMUSED',
        'status' => 'sold',
        'source' => 'userman',
    ]);

    $again = app(RouterImportService::class)->import($router, $user, $fake);
    expect($again['userman_plans_created'])->toBe(0)
        ->and($again['userman_vouchers_created'])->toBe(0);
});

test('provisioner creates both hotspot and user-manager users', function () {
    [$team, $user, $router] = routerTeam();
    $plan = Plan::query()->first();
    $plan->update(['duration_minutes' => 120, 'data_limit_bytes' => 1073741824]);
    $voucher = Voucher::factory()->for($team)->for($plan)->create([
        'code' => 'DUAL001',
        'password' => 'pw1234',
    ]);

    $fake = new FakeRouterClient([
        '/tool/user-manager/user' => [['customer' => 'admin', 'username' => 'someone']],
    ]);
    $factory = new class extends RouterClientFactory
    {
        public FakeRouterClient $client;

        public function make(Router $router): RouterClient
        {
            return $this->client;
        }
    };
    $factory->client = $fake;

    $provisioner = new RouterProvisioner($factory, app(ActivityLogger::class));

    expect($provisioner->provision($voucher))->toBeTrue()
        ->and(collect($fake->raw()['/ip/hotspot/user'])->pluck('name'))->toContain('DUAL001')
        ->and(collect($fake->raw()['/tool/user-manager/user'])->pluck('username'))->toContain('DUAL001');

    $local = collect($fake->raw()['/ip/hotspot/user'])->firstWhere('name', 'DUAL001');
    expect($local['limit-uptime'] ?? null)->toBe('2h')
        ->and($local['limit-bytes-total'] ?? null)->toBe('1073741824');
});

test('provisioner sets limits on an existing local user when add traps as duplicate', function () {
    [$team, $user, $router] = routerTeam();
    $plan = Plan::query()->first();
    $plan->update(['duration_minutes' => 120, 'data_limit_bytes' => 1073741824]);
    $voucher = Voucher::factory()->for($team)->for($plan)->create([
        'code' => 'POOL001',
        'password' => 'pw1234',
        'router_user_id' => 'POOL001',
    ]);

    $fake = new class(['/ip/hotspot/user' => [['.id' => '*1', 'name' => 'POOL001']], '/tool/user-manager/user' => [['customer' => 'admin', 'username' => 'someone']]]) extends FakeRouterClient
    {
        public function post(string $path, array $data = []): mixed
        {
            if ($path === '/ip/hotspot/user') {
                throw new RouterException('already exists');
            }

            return parent::post($path, $data);
        }
    };
    $factory = new class extends RouterClientFactory
    {
        public FakeRouterClient $client;

        public function make(Router $router): RouterClient
        {
            return $this->client;
        }
    };
    $factory->client = $fake;

    $provisioner = new RouterProvisioner($factory, app(ActivityLogger::class));

    expect($provisioner->provision($voucher))->toBeTrue()
        ->and(collect($fake->raw()['/ip/hotspot/user'])->pluck('limit-uptime'))->toContain('2h');
});

test('test connection shows a success message when the router responds', function () {
    [$team, $user, $router] = routerTeam();

    $this->actingAs($user)
        ->post("/{$team->slug}/router/test")
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Connected:'))
        ->assertInertiaFlash('toast.type', 'success');

    expect($router->fresh()->status->value)->toBe('online');

    // The banner data must reach the page props on the follow-up GET.
    $this->actingAs($user)
        ->get("/{$team->slug}/router")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('flash.success', fn ($v) => is_string($v) && str_contains($v, 'Connected:'))
        );
});

test('test connection shows a failure message when the router is unreachable', function () {
    [$team, $user, $router] = routerTeam();
    $router->update(['driver' => 'rest', 'host' => '127.0.0.1', 'port' => 9, 'use_ssl' => false]);

    $this->actingAs($user)
        ->post("/{$team->slug}/router/test")
        ->assertRedirect()
        ->assertSessionHasErrors('router')
        ->assertInertiaFlash('toast.type', 'error');

    expect($router->fresh()->status->value)->toBe('offline');
});

test('import endpoint reports success counts', function () {
    [$team, $user, $router] = routerTeam();

    $this->actingAs($user)
        ->post("/{$team->slug}/router/import")
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Import complete:'))
        ->assertInertiaFlash('toast.type', 'success');
});

test('userman-source voucher provisions via user-manager even when local hotspot creation fails', function () {
    [$team, $user, $router] = routerTeam();
    $plan = Plan::factory()->for($team)->create([
        'name' => '1GB',
        'router_profile_name' => '1GB',
        'source' => 'userman',
    ]);
    $voucher = Voucher::factory()->for($team)->for($plan)->create([
        'code' => 'UMONLY01',
        'password' => 'pw1234',
        'source' => 'userman',
    ]);

    $fake = new class extends FakeRouterClient
    {
        public function post(string $path, array $data = []): mixed
        {
            if ($path === '/ip/hotspot/user') {
                throw new RouterException('no such profile (simulated)');
            }

            return parent::post($path, $data);
        }
    };
    // Re-seed fixtures the anonymous fake lost by not calling the parent constructor properly.
    $fakeData = new FakeRouterClient([
        '/tool/user-manager/user' => [['customer' => 'admin', 'username' => 'someone']],
    ]);
    $seed = new ReflectionProperty(FakeRouterClient::class, 'data');
    $seed->setValue($fake, $seed->getValue($fakeData));

    $factory = new class extends RouterClientFactory
    {
        public FakeRouterClient $client;

        public function make(Router $router): RouterClient
        {
            return $this->client;
        }
    };
    $factory->client = $fake;

    $provisioner = new RouterProvisioner($factory, app(ActivityLogger::class));

    // Local channel is skipped for userman-source vouchers; Userman creation succeeds.
    expect($provisioner->provision($voucher))->toBeTrue()
        ->and(collect($fake->raw()['/ip/hotspot/user'] ?? [])->pluck('name'))->not->toContain('UMONLY01')
        ->and(collect($fake->raw()['/tool/user-manager/user'])->pluck('username'))->toContain('UMONLY01')
        // Profile assignment is attempted for userman-source vouchers.
        ->and(collect($fake->raw()['/tool/user-manager/user-profile'] ?? [])->pluck('user'))->toContain('UMONLY01');
});

test('fresh router apply creates bridge ports lan dhcp nat and hotspot server', function () {
    [, $user, $router] = routerTeam();
    $fake = new FakeRouterClient;
    $applier = app(RouterConfigApplier::class);
    $inputs = [
        'bridge_name' => 'bridge1',
        'lan_ports' => ['ether2', 'ether3', 'ether4', 'ether5'],
        'lan_ip' => '192.168.88.1/24',
        'wan_interface' => 'ether1',
        'hotspot_profile_name' => 'hsprof1',
        'hotspot_server_name' => 'hotspot1',
        'hotspot_dns' => 'hotspot.test',
    ];

    $first = $applier->apply($router, $user, $inputs, dryRun: false, client: $fake);

    expect($first['applied'])->not->toBeEmpty()
        ->and(collect($fake->raw()['/interface/bridge'])->pluck('name'))->toContain('bridge1')
        ->and(collect($fake->raw()['/interface/bridge/port'])->pluck('interface'))->toContain('ether2')
        ->and(collect($fake->raw()['/interface/bridge/port'])->pluck('bridge'))->toContain('bridge1')
        ->and(collect($fake->raw()['/ip/address'])->pluck('address'))->toContain('192.168.88.1/24')
        ->and(collect($fake->raw()['/ip/dhcp-server/network'])->pluck('gateway'))->toContain('192.168.88.1')
        ->and(collect($fake->raw()['/ip/hotspot/profile'])->pluck('name'))->toContain('hsprof1')
        ->and(collect($fake->raw()['/ip/hotspot/server'])->pluck('profile'))->toContain('hsprof1')
        ->and(collect($fake->raw()['/ip/firewall/nat'])->pluck('action'))->toContain('masquerade');

    $second = $applier->apply($router, $user, $inputs, dryRun: false, client: $fake);
    expect($second['applied'])->toBeEmpty();
});

test('session sync activates vouchers from active sessions and disables router-disabled users', function () {
    [$team, $user, $router] = routerTeam();
    $plan = Plan::query()->first();
    $activeVoucher = Voucher::factory()->for($team)->for($plan)->create([
        'code' => 'SYNC0001', 'status' => VoucherStatus::Sold,
    ]);
    $disabledVoucher = Voucher::factory()->for($team)->for($plan)->create([
        'code' => 'SYNC0002', 'status' => VoucherStatus::Active,
    ]);

    $fake = new FakeRouterClient([
        '/ip/hotspot/active' => [
            ['user' => 'SYNC0001', 'mac-address' => 'AA:BB:CC:DD:EE:FF', 'server' => 'hotspot1'],
        ],
        '/ip/hotspot/user' => [
            ['name' => 'SYNC0002', 'disabled' => 'yes'],
        ],
        '/tool/user-manager/session' => [],
        '/tool/user-manager/user' => [
            ['username' => 'SYNC0001', 'download-used' => '1048576', 'upload-used' => '524288', 'uptime-used' => '2h30m'],
        ],
    ]);

    $counts = app(RouterSessionSyncService::class)->sync($router, $fake);

    expect($counts['activated'])->toBe(1)
        ->and($counts['disabled'])->toBe(1)
        ->and($activeVoucher->fresh()->status)->toBe(VoucherStatus::Active)
        ->and($activeVoucher->fresh()->mac_address)->toBe('AA:BB:CC:DD:EE:FF')
        ->and($disabledVoucher->fresh()->status)->toBe(VoucherStatus::Disabled)
        ->and($counts['usage_updated'])->toBe(1)
        ->and($activeVoucher->fresh()->data_used_bytes)->toBe(1572864)
        ->and($activeVoucher->fresh()->uptime_used_seconds)->toBe(9000);
});

test('sync-sessions and detect-drift commands run successfully', function () {
    [$team, $user, $router] = routerTeam();

    $this->artisan('router:sync-sessions')->assertSuccessful();
    $this->artisan('router:detect-drift')->assertSuccessful();

    expect(ConfigComponent::query()->where('router_id', $router->id)->count())->toBeGreaterThan(10);
});

test('provision releases the per-router lock afterwards', function () {
    [$team, $user, $router] = routerTeam();
    $plan = Plan::query()->first();
    $voucher = Voucher::factory()->for($team)->for($plan)->create([
        'code' => 'LOCK001', 'password' => 'pw1234',
    ]);

    $fake = new FakeRouterClient([
        '/tool/user-manager/user' => [['customer' => 'admin', 'username' => 'someone']],
    ]);
    $factory = new class extends RouterClientFactory
    {
        public FakeRouterClient $client;

        public function make(Router $router): RouterClient
        {
            return $this->client;
        }
    };
    $factory->client = $fake;

    $provisioner = new RouterProvisioner($factory, app(ActivityLogger::class));
    expect($provisioner->provision($voucher))->toBeTrue();

    $lock = Cache::lock($router->lockKey(), 10);
    expect($lock->acquire())->toBeTrue();
    $lock->release();
});

test('hotspot profile pusher creates and updates managed profiles but skips unmanaged ones', function () {
    [$team, $user, $router] = routerTeam();
    $plan = Plan::factory()->for($team)->create([
        'name' => 'Push Plan',
        'router_profile_name' => 'push-plan',
        'rate_limit' => '1M/2M',
        'duration_minutes' => 1440,
        'shared_users' => 2,
        'source' => 'app',
    ]);
    $pusher = app(\App\Services\HotspotProfilePusher::class);
    $fake = new FakeRouterClient;

    expect($pusher->push($plan, $fake))->toBeTrue()
        ->and(collect($fake->raw()['/ip/hotspot/user-profile'])->pluck('name'))->toContain('push-plan');

    $plan->update(['rate_limit' => '5M/5M']);
    expect($pusher->push($plan->fresh(), $fake))->toBeTrue()
        ->and(collect($fake->raw()['/ip/hotspot/user-profile'])->firstWhere('name', 'push-plan')['rate-limit'])->toBe('5M/5M');

    // Unmanaged pre-existing profile: never overwritten.
    $unmanagedPlan = Plan::factory()->for($team)->create([
        'name' => 'Legacy Plan',
        'router_profile_name' => 'legacy-profile',
        'rate_limit' => '9M/9M',
        'source' => 'app',
    ]);
    $fake2 = new FakeRouterClient([
        '/ip/hotspot/user-profile' => [
            ['name' => 'legacy-profile', 'rate-limit' => '512K/512K'],
        ],
    ]);

    expect($pusher->push($unmanagedPlan, $fake2))->toBeFalse()
        ->and($fake2->raw()['/ip/hotspot/user-profile'][0]['rate-limit'])->toBe('512K/512K');
});

test('bootstrap snippet restricts API to app server and creates least privilege user', function () {
    $result = app(BootstrapSnippetService::class)->generate('192.168.88.2');

    expect($result['script'])->toContain('192.168.88.2')
        ->and($result['script'])->toContain('name=app-api')
        ->and($result['script'])->toContain($result['password'])
        ->and($result['username'])->toBe('app-api');
});

test('factory resolves binary api driver for v6 routers', function () {
    [, , $router] = routerTeam();
    $router->update(['driver' => 'binary_api']);

    expect((new RouterClientFactory)->make($router))
        ->toBeInstanceOf(BinaryApiDriver::class);
});

test('bootstrap snippet can set identity and timezone for fresh routers', function () {
    $result = app(BootstrapSnippetService::class)->generate(
        '10.100.88.10',
        identity: 'GECHAAN NETWORK',
        timezone: 'Africa/Lagos',
    );

    expect($result['script'])->toContain('/system identity set name="GECHAAN NETWORK"')
        ->and($result['script'])->toContain('/system clock set time-zone-name=Africa/Lagos')
        ->and($result['script'])->toContain('NTP (time sync is critical');
});

test('health check command updates router status for fake driver', function () {
    [, , $router] = routerTeam();
    $router->update(['driver' => 'fake']);

    $this->artisan('router:health-check')->assertSuccessful();

    expect($router->fresh()->status->value)->toBe('online')
        ->and($router->fresh()->last_seen_at)->not->toBeNull();
});
