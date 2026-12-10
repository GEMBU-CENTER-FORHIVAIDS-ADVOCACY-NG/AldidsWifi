<?php

use App\Enums\RouterStatus;
use App\Enums\TeamRole;
use App\Models\Plan;
use App\Models\Router;
use App\Models\RouterSnapshot;
use App\Models\User;
use App\Router\FakeRouterClient;
use App\Router\RouterClient;
use App\Router\RouterClientFactory;
use App\Router\RouterException;
use App\Services\RouterConfigApplier;
use App\Support\TenantContext;
use Inertia\Testing\AssertableInertia as Assert;

function repairTeam(): array
{
    [$team, $user] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $router = Router::factory()->for($team)->create(['driver' => 'fake']);
    Plan::factory()->for($team)->create([
        'name' => 'Hourly', 'router_profile_name' => 'hourly-profile', 'rate_limit' => '9M/9M',
    ]);

    return [$team, $user, $router];
}

test('repair applies only the requested component', function () {
    [, $user, $router] = repairTeam();
    $fake = new FakeRouterClient;

    $result = app(RouterConfigApplier::class)->apply($router, $user, [], dryRun: true, client: $fake, onlyComponents: ['ip-pool']);

    expect(array_keys($result['diff']))->toBe(['ip-pool'])
        ->and($result['run']->type->value)->toBe('repair');

    $applied = app(RouterConfigApplier::class)->apply($router, $user, [], dryRun: false, client: $fake, onlyComponents: ['ip-pool']);

    expect($applied['applied'])->toContain('ip-pool:create:hotspot-pool')
        ->and(collect($fake->raw()['/ip/pool'])->pluck('name'))->toContain('hotspot-pool')
        ->and($fake->raw()['/ip/hotspot/user-profile'])->toBeEmpty()
        ->and($applied['run']->type->value)->toBe('repair');
});

test('repair rejects unsupported components', function () {
    [, $user, $router] = repairTeam();

    app(RouterConfigApplier::class)->apply($router, $user, [], dryRun: true, client: new FakeRouterClient, onlyComponents: ['radius']);
})->throws(RouterException::class);

test('apply takes a state snapshot and rollback undoes its creates', function () {
    [, $user, $router] = repairTeam();
    $fake = new FakeRouterClient;
    $applier = app(RouterConfigApplier::class);

    $applier->apply($router, $user, [], dryRun: false, client: $fake);

    expect(collect($fake->raw()['/ip/pool'])->pluck('name'))->toContain('hotspot-pool')
        ->and(collect($fake->raw()['/ip/hotspot/user-profile'])->pluck('name'))->toContain('hourly-profile');

    $snapshot = $router->snapshots()->where('type', 'state')->latest('id')->first();
    expect($snapshot)->not->toBeNull();

    $result = $applier->rollback($router, $user, $snapshot, $fake);

    expect($result['failed'])->toBe(0)
        ->and($result['actions'])->toContain('ip-pool:delete:hotspot-pool')
        ->and($result['actions'])->toContain('hotspot-user-profiles:delete:hourly-profile')
        ->and($fake->raw()['/ip/pool'])->toBeEmpty()
        ->and($fake->raw()['/ip/hotspot/user-profile'])->toBeEmpty()
        ->and($result['run']->type->value)->toBe('rollback');

    // Rollback took its own pre-rollback state snapshot first.
    expect($router->snapshots()->where('type', 'state')->count())->toBeGreaterThanOrEqual(2);

    $this->assertDatabaseHas('activity_logs', [
        'action' => 'router.config.rolled_back',
        'subject_id' => $router->id,
    ]);
});

test('rollback restores updated managed values and recreates deleted managed rows', function () {
    [, $user, $router] = repairTeam();
    $fake = new FakeRouterClient([
        '/ip/hotspot/user-profile' => [
            ['.id' => '*1', 'name' => 'hourly-profile', 'rate-limit' => '512K/512K', 'comment' => 'managed-by:aldidswifi'],
        ],
    ]);
    $applier = app(RouterConfigApplier::class);

    $applier->apply($router, $user, [], dryRun: false, client: $fake, onlyComponents: ['hotspot-user-profiles']);
    expect(collect($fake->raw()['/ip/hotspot/user-profile'])->firstWhere('name', 'hourly-profile')['rate-limit'])->toBe('9M/9M');

    $snapshot = $router->snapshots()->where('type', 'state')->latest('id')->first();

    // External drift: someone edits the profile, then deletes it.
    $fake->put('/ip/hotspot/user-profile/*1', ['rate-limit' => '1M/1M']);
    $fake->delete('/ip/hotspot/user-profile/*1');
    expect($fake->raw()['/ip/hotspot/user-profile'])->toBeEmpty();

    $result = $applier->rollback($router, $user, $snapshot, $fake);

    expect($result['actions'])->toContain('hotspot-user-profiles:create:hourly-profile')
        ->and(collect($fake->raw()['/ip/hotspot/user-profile'])->firstWhere('name', 'hourly-profile')['rate-limit'])
        ->toBe('512K/512K');
});

test('rollback never touches unmanaged objects and refuses export snapshots', function () {
    [, $user, $router] = repairTeam();
    $fake = new FakeRouterClient([
        '/ip/hotspot/user-profile' => [
            ['.id' => '*1', 'name' => 'operator-profile', 'rate-limit' => '2M/2M', 'comment' => 'operator-owned'],
        ],
    ]);
    $applier = app(RouterConfigApplier::class);

    $applier->apply($router, $user, [], dryRun: false, client: $fake);
    $snapshot = $router->snapshots()->where('type', 'state')->latest('id')->first();

    $applier->rollback($router, $user, $snapshot, $fake);

    // The unmanaged profile survived apply and rollback untouched.
    $rows = collect($fake->raw()['/ip/hotspot/user-profile']);
    expect($rows->firstWhere('name', 'operator-profile')['rate-limit'])->toBe('2M/2M');

    $export = $router->snapshots()->where('type', 'export')->latest('id')->first();
    expect($export)->not->toBeNull();

    try {
        $applier->rollback($router, $user, $export, $fake);
        $this->fail('Expected export rollback to be refused.');
    } catch (RouterException $e) {
        expect($e->getMessage())->toContain('download-only');
    }
});

test('a failing write is recorded per step and does not abort the rest of the apply', function () {
    [, $user, $router] = repairTeam();

    $fake = new class extends FakeRouterClient
    {
        public function post(string $path, array $data = []): mixed
        {
            if (str_contains($path, '/ip/pool')) {
                throw new RouterException('pool boom');
            }

            return parent::post($path, $data);
        }
    };

    $result = app(RouterConfigApplier::class)->apply($router, $user, [], dryRun: false, client: $fake);

    expect($result['failed'])->toBeGreaterThanOrEqual(1)
        ->and(collect($result['steps'])->where('status', 'failed')->pluck('error')->all())
        ->toContain('pool boom')
        ->and($result['applied'])->toContain('dns:update:dns')
        ->and($fake->raw()['/ip/pool'])->toBeEmpty();
});

test('http repair, rollback and snapshot download work with permissions', function () {
    [$team, $owner, $router] = repairTeam();
    $router->update(['status' => RouterStatus::Online]);

    $fake = new FakeRouterClient;
    $factory = new class($fake) extends RouterClientFactory
    {
        public function __construct(protected FakeRouterClient $client) {}

        public function make(Router $router): RouterClient
        {
            return $this->client;
        }
    };
    $this->app->instance(RouterClientFactory::class, $factory);

    // Dry-run repair previews one component only.
    $this->actingAs($owner)
        ->post("/{$team->slug}/router/repair", ['component' => 'ip-pool', 'dry_run' => true])
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'dry run'));
    expect($fake->raw()['/ip/pool'])->toBeEmpty();

    // Real repair creates the pool.
    $this->actingAs($owner)
        ->post("/{$team->slug}/router/repair", ['component' => 'ip-pool'])
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'ip-pool repaired'));
    expect(collect($fake->raw()['/ip/pool'])->pluck('name'))->toContain('hotspot-pool');

    // Router page lists snapshots with a rollback action.
    $snapshot = RouterSnapshot::query()->where('router_id', $router->id)->where('type', 'state')->latest('id')->first();
    $this->actingAs($owner)
        ->get("/{$team->slug}/router")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('router/index')
            ->has('snapshots')
            ->where('supportedComponents.0', 'bridge')
        );

    // Snapshot download carries the export payload.
    $download = $this->actingAs($owner)->get("/{$team->slug}/router/snapshots/{$snapshot->id}/download");
    $download->assertOk();
    expect($download->headers->get('Content-Disposition'))->toContain('attachment');

    // Rollback over HTTP removes the pool again.
    $this->actingAs($owner)
        ->post("/{$team->slug}/router/rollback/{$snapshot->id}")
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Rolled back'));
    expect($fake->raw()['/ip/pool'])->toBeEmpty();

    // Cashiers cannot repair or roll back.
    $cashier = User::factory()->create();
    $team->members()->attach($cashier, ['role' => TeamRole::Cashier->value]);

    $this->actingAs($cashier)
        ->post("/{$team->slug}/router/repair", ['component' => 'ip-pool'])
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post("/{$team->slug}/router/rollback/{$snapshot->id}")
        ->assertForbidden();

    $this->actingAs($cashier)
        ->get("/{$team->slug}/router/snapshots/{$snapshot->id}/download")
        ->assertForbidden();
});

test('pre-flight aborts before snapshots or writes when the router is unreachable', function () {
    [, $user, $router] = repairTeam();

    $fake = new class extends FakeRouterClient
    {
        public function systemInfo(): array
        {
            throw new RouterException('connection refused');
        }
    };

    try {
        app(RouterConfigApplier::class)->apply($router, $user, [], dryRun: false, client: $fake);
        $this->fail('Expected pre-flight to abort the apply.');
    } catch (RouterException $e) {
        expect($e->getMessage())->toContain('Pre-flight check failed');
    }

    expect($router->snapshots()->count())->toBe(0)
        ->and(collect($fake->calls)->where('method', 'POST'))->toBeEmpty()
        ->and(collect($fake->calls)->where('method', 'PUT'))->toBeEmpty();
});

test('failed app-server ping after apply is a warning, not a rollback', function () {
    [$team, $user, $router] = repairTeam();
    $team->update(['settings' => array_merge($team->settings ?? [], [
        'router' => ['app_server_ip' => '192.0.2.55'],
    ])]);

    $fake = new FakeRouterClient;
    $result = app(RouterConfigApplier::class)->apply($router, $user, [], dryRun: false, client: $fake);

    expect($result['verification']['status'])->toBe('warning')
        ->and($result['verification']['detail'])->toContain('192.0.2.55')
        ->and(collect($fake->raw()['/ip/pool'])->pluck('name'))->toContain('hotspot-pool')
        ->and(collect($result['steps'])->where('action', 'ping-app-server')->where('status', 'failed'))
        ->toHaveCount(1);
});

test('lost management connection after apply auto-rolls back to the pre-apply snapshot', function () {
    [, $user, $router] = repairTeam();

    $fake = new class extends FakeRouterClient
    {
        public int $systemInfoCalls = 0;

        public function systemInfo(): array
        {
            if (++$this->systemInfoCalls > 1) {
                throw new RouterException('connection lost');
            }

            return parent::systemInfo();
        }
    };

    $factory = new class($fake) extends RouterClientFactory
    {
        public function __construct(protected FakeRouterClient $client) {}

        public function make(Router $router): RouterClient
        {
            return $this->client;
        }
    };
    $this->app->instance(RouterClientFactory::class, $factory);

    $result = app(RouterConfigApplier::class)->apply($router, $user, [], dryRun: false, client: $fake);

    expect($result['verification']['status'])->toBe('rolled-back')
        ->and($result['verification']['detail'])->toContain('automatically rolled back')
        ->and($fake->raw()['/ip/pool'])->toBeEmpty()
        ->and($fake->raw()['/ip/hotspot/user-profile'])->toBeEmpty();

    $this->assertDatabaseHas('config_runs', [
        'router_id' => $router->id,
        'type' => 'rollback',
    ]);
});

test('unreachable router after apply is reported as lockout-suspected', function () {
    [, $user, $router] = repairTeam();

    $fake = new class extends FakeRouterClient
    {
        public int $systemInfoCalls = 0;

        public int $exportCalls = 0;

        public function systemInfo(): array
        {
            if (++$this->systemInfoCalls > 1) {
                throw new RouterException('connection lost');
            }

            return parent::systemInfo();
        }

        public function export(): string
        {
            if (++$this->exportCalls > 1) {
                throw new RouterException('connection lost');
            }

            return parent::export();
        }
    };

    $factory = new class($fake) extends RouterClientFactory
    {
        public function __construct(protected FakeRouterClient $client) {}

        public function make(Router $router): RouterClient
        {
            return $this->client;
        }
    };
    $this->app->instance(RouterClientFactory::class, $factory);

    $result = app(RouterConfigApplier::class)->apply($router, $user, [], dryRun: false, client: $fake);

    expect($result['verification']['status'])->toBe('lockout-suspected')
        ->and($result['verification']['detail'])->toContain('unreachable after apply')
        ->and($result['run']->result)->toContain('LOCKOUT SUSPECTED')
        // The apply itself landed; only the rollback was impossible.
        ->and(collect($fake->raw()['/ip/pool'])->pluck('name'))->toContain('hotspot-pool');
});
