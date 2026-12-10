<?php

use App\Enums\TeamRole;
use App\Models\Router;
use App\Models\User;
use App\Router\FakeRouterClient;
use App\Router\RouterClient;
use App\Router\RouterClientFactory;
use App\Services\RouterSessionSyncService;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

function sessionFakeClient(): FakeRouterClient
{
    return new FakeRouterClient([
        '/ip/hotspot/active' => [
            [
                '.id' => '*1', 'user' => 'CODE0001', 'address' => '192.168.88.10',
                'mac-address' => 'AA:BB:CC:DD:EE:FF', 'uptime' => '1h2m',
                'bytes-in' => '2048', 'bytes-out' => '1024',
            ],
        ],
        '/tool/user-manager/session' => [
            [
                '.id' => '*9', 'user' => 'CODE0002', 'active' => 'true',
                'user-ip' => '192.168.88.11', 'calling-station-id' => 'BB:CC:DD:EE:FF:00',
                'uptime' => '3h', 'download' => '1073741824', 'upload' => '524288',
            ],
            [
                '.id' => '*10', 'user' => 'OLDSESSION', 'active' => 'false',
            ],
        ],
        '/tool/user-manager/user' => [
            ['.id' => '*7', 'username' => 'CODE0002', 'disabled' => 'false'],
        ],
        '/tool/user-manager/profile' => [],
    ]);
}

function bindSessionFake(FakeRouterClient $fake): void
{
    $factory = new class($fake) extends RouterClientFactory
    {
        public function __construct(protected FakeRouterClient $client) {}

        public function make(Router $router): RouterClient
        {
            return $this->client;
        }
    };

    app()->instance(RouterClientFactory::class, $factory);
}

test('active sessions list merges hotspot and active Userman sessions only', function () {
    [$team] = tenantWithUser();
    $router = Router::factory()->for($team)->online()->create(['driver' => 'fake']);
    $fake = sessionFakeClient();

    $sessions = app(RouterSessionSyncService::class)->listActiveSessions($router, $fake);

    expect($sessions)->toHaveCount(2)
        ->and($sessions[0])->toMatchArray([
            'username' => 'CODE0001', 'source' => 'hotspot', 'sessionId' => '*1',
            'ip' => '192.168.88.10', 'mac' => 'AA:BB:CC:DD:EE:FF',
            'uptime' => '1h2m', 'bytesIn' => '2048', 'bytesOut' => '1024',
        ])
        ->and($sessions[1])->toMatchArray([
            'username' => 'CODE0002', 'source' => 'userman', 'sessionId' => '*9',
            'ip' => '192.168.88.11', 'bytesIn' => '1073741824',
        ]);
});

test('kick removes a hotspot session and disables a Userman user', function () {
    [$team] = tenantWithUser();
    $router = Router::factory()->for($team)->online()->create(['driver' => 'fake']);
    $fake = sessionFakeClient();
    $service = app(RouterSessionSyncService::class);

    expect($service->kick($router, 'hotspot', '*1', 'CODE0001', $fake))->toBeTrue()
        ->and(collect($fake->calls)->where('method', 'DELETE')->pluck('path')->all())
        ->toContain('/ip/hotspot/active/*1');

    expect($service->kick($router, 'userman', '*9', 'CODE0002', $fake))->toBeTrue()
        ->and(collect($fake->calls)->where('method', 'PUT')->first()['path'])
        ->toBe('/tool/user-manager/user/*7')
        ->and(collect($fake->calls)->where('method', 'PUT')->first()['data'])
        ->toBe(['disabled' => 'yes']);

    expect($service->kick($router, 'userman', null, 'NOPE', $fake))->toBeFalse();

    // The per-router lock is released after each kick.
    $lock = Cache::lock($router->lockKey(), 10);
    expect($lock->acquire())->toBeTrue();
    $lock->release();
});

test('router page exposes live sessions to managers only and kick is audited', function () {
    [$team, $owner] = tenantWithUser();
    $router = Router::factory()->for($team)->online()->create(['driver' => 'fake']);
    $fake = sessionFakeClient();
    bindSessionFake($fake);

    $this->actingAs($owner)
        ->get("/{$team->slug}/router")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('router/index')
            ->where('canManage', true)
            ->has('activeSessions', 2)
            ->where('activeSessions.0.username', 'CODE0001')
            ->where('activeSessions.1.source', 'userman')
        );

    $cashier = User::factory()->create();
    $team->members()->attach($cashier, ['role' => TeamRole::Cashier->value]);

    // Live session rows are hidden without router-manage permission,
    // and a cashier cannot kick sessions either.
    $this->actingAs($cashier)
        ->get("/{$team->slug}/router")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('canManage', false)
            ->has('activeSessions', 0)
        );

    $deletesBefore = collect($fake->calls)->where('method', 'DELETE')->count();

    $this->actingAs($cashier)
        ->post("/{$team->slug}/router/sessions/kick", [
            'source' => 'hotspot', 'session_id' => '*1', 'username' => 'CODE0001',
        ])
        ->assertForbidden();

    expect(collect($fake->calls)->where('method', 'DELETE')->count())->toBe($deletesBefore);

    $this->actingAs($owner)
        ->post("/{$team->slug}/router/sessions/kick", [
            'source' => 'hotspot', 'session_id' => '*1', 'username' => 'CODE0001',
        ])
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Session kicked'));

    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'router.session.kicked',
        'subject_id' => $router->id,
    ]);

    // Hotspot kicks require a session id.
    $this->actingAs($owner)
        ->post("/{$team->slug}/router/sessions/kick", ['source' => 'hotspot'])
        ->assertSessionHasErrors('session_id');
});
