<?php

use App\Enums\ConfigComponentStatus;
use App\Enums\RouterDriver;
use App\Enums\SaleStatus;
use App\Enums\TeamRole;
use App\Enums\VoucherStatus;
use App\Mail\DailySalesReportMail;
use App\Mail\RouterOfflineMail;
use App\Models\ActivityLog;
use App\Models\CashShift;
use App\Models\ConfigComponent;
use App\Models\ConfigRun;
use App\Models\HourlyActiveSession;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\Router;
use App\Models\RouterMetricSample;
use App\Models\Sale;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Voucher;
use App\Router\FakeRouterClient;
use App\Router\RouterClient;
use App\Router\RouterClientFactory;
use App\Router\RouterException;
use App\Services\DailySalesSummaryService;
use App\Services\RouterDriverDetector;
use App\Services\RouterMetricSampler;
use App\Services\RouterScanner;
use App\Services\RouterSessionSyncService;
use App\Services\SalesReportService;
use App\Support\PayloadSanitizer;
use App\Support\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

test('scanner reports WAN type, VLANs, firewall app rule, html directory, NTP and counts', function () {
    [$team, $owner] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $team->update(['settings' => array_merge($team->settings ?? [], [
        'router' => ['app_server_ip' => '192.0.2.10', 'bridge_name' => 'bridge1'],
    ])]);
    $router = Router::factory()->for($team)->create(['driver' => 'fake']);

    $fake = new FakeRouterClient([
        '/ip/dhcp-client' => [['interface' => 'ether1', 'status' => 'bound', 'disabled' => 'false']],
        '/interface/vlan' => [['name' => 'vlan10', 'interface' => 'bridge1', 'vlan-id' => '10']],
        '/ip/firewall/filter' => [['chain' => 'input', 'action' => 'accept', 'src-address' => '192.0.2.10']],
        '/ip/hotspot/profile' => [['name' => 'hsprof1', 'html-directory' => 'custom-pages']],
        '/system/ntp/client' => [['enabled' => 'yes']],
        '/system/clock' => ['time-zone-name' => 'Africa/Lagos'],
        '/ip/hotspot/user' => [['name' => 'USER001'], ['name' => 'USER002']],
        '/ip/hotspot/active' => [['user' => 'USER001']],
        '/system/scheduler' => [['name' => 'nightly']],
        '/system/script' => [['name' => 'job1'], ['name' => 'job2']],
        '/system/logging' => [['topics' => 'info'], ['topics' => 'error']],
    ]);

    app(RouterScanner::class)->scan($router, $owner, $fake);

    $component = fn (string $key) => ConfigComponent::query()->where('router_id', $router->id)->where('key', $key)->first();

    expect($component('wan')->status)->toBe(ConfigComponentStatus::Ok)
        ->and($component('wan')->last_error)->toContain('DHCP client')
        ->and($component('vlans')->last_error)->toContain('1 VLAN')
        ->and($component('firewall-app-server')->status)->toBe(ConfigComponentStatus::Ok)
        ->and($component('hotspot-html-directory')->status)->toBe(ConfigComponentStatus::Drifted)
        ->and($component('ntp')->status)->toBe(ConfigComponentStatus::Ok)
        ->and($component('hotspot-users')->last_error)->toContain('2 hotspot user(s)')
        ->and($component('active-sessions')->last_error)->toContain('1 active hotspot session(s)')
        ->and($component('scheduler')->last_error)->toContain('1 scheduler')
        ->and($component('logging')->last_error)->toContain('2 logging topic(s)');
});

test('portal purchase enforces gateway min/max and passes the service fee through', function () {
    [$team] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create(['price' => 500]);
    PaymentGateway::factory()->for($team)->create([
        'provider' => 'paystack', 'enabled' => true,
        'extra' => ['min_amount' => 1000, 'max_amount' => 5000, 'fee_pass_through' => true, 'fee_pct' => 1.5],
    ]);

    // Below minimum: blocked before any gateway call.
    $this->post("/p/{$team->slug}/purchase", [
        'provider' => 'paystack', 'plan_id' => $plan->id, 'qty' => 1, 'phone' => '08030000000',
    ])->assertSessionHasErrors('provider');
    $this->assertDatabaseMissing('sales', ['team_id' => $team->id]);

    // Within limits: 2 x 500 = 1000 + 1.5% fee = 1015.00 charged.
    Http::fake([
        'api.paystack.co/transaction/initialize' => Http::response([
            'status' => true,
            'data' => ['authorization_url' => 'https://checkout.paystack.com/test123', 'reference' => 'x'],
        ], 200),
    ]);

    $this->post("/p/{$team->slug}/purchase", [
        'provider' => 'paystack', 'plan_id' => $plan->id, 'qty' => 2, 'phone' => '08030000000',
    ])->assertRedirect('https://checkout.paystack.com/test123');

    $sale = Sale::query()->where('team_id', $team->id)->first();
    expect($sale)->not->toBeNull()
        ->and((float) $sale->total)->toBe(1015.0)
        ->and((float) $sale->subtotal)->toBe(1000.0)
        ->and($sale->notes)->toContain('service fee');
});

test('gateway settings validate min/max and expose them masked-safe', function () {
    [$team, $owner] = tenantWithUser();

    $this->actingAs($owner)
        ->patch("/{$team->slug}/payments/gateways/paystack", [
            'mode' => 'test', 'enabled' => true,
            'min_amount' => 500, 'max_amount' => 100,
        ])
        ->assertSessionHasErrors('max_amount');

    $this->actingAs($owner)
        ->patch("/{$team->slug}/payments/gateways/paystack", [
            'mode' => 'test', 'enabled' => true,
            'min_amount' => 100, 'max_amount' => 10000,
            'fee_pass_through' => true, 'fee_pct' => 2.5,
        ])
        ->assertRedirect();

    $gateway = PaymentGateway::query()->where('team_id', $team->id)->first();
    expect($gateway->toPublicArray()['minAmount'])->toBe('100.00')
        ->and($gateway->toPublicArray()['feePassThrough'])->toBeTrue()
        ->and($gateway->toPublicArray()['feePct'])->toBe('2.50');
});

test('report presets save apply and delete', function () {
    [$team, $owner] = tenantWithUser();

    $this->actingAs($owner)
        ->post("/{$team->slug}/reports/presets", [
            'name' => 'POS cash 30d',
            'filters' => ['range' => '30d', 'channel' => 'pos', 'method' => 'cash', 'status' => 'paid'],
        ])
        ->assertRedirect();

    expect($team->fresh()->setting('report_presets'))->toContain([
        'name' => 'POS cash 30d',
        'filters' => ['range' => '30d', 'channel' => 'pos', 'method' => 'cash', 'status' => 'paid'],
    ]);

    $this->actingAs($owner)
        ->get("/{$team->slug}/reports")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('presets', 1)
            ->where('presets.0.name', 'POS cash 30d')
        );

    $this->actingAs($owner)
        ->delete("/{$team->slug}/reports/presets/".urlencode('POS cash 30d'))
        ->assertRedirect();

    expect($team->fresh()->setting('report_presets'))->toBeEmpty();
});

test('config-run history lists runs filtered by type with permissions', function () {
    [$team, $owner] = tenantWithUser();
    $router = Router::factory()->for($team)->create();
    ConfigRun::create([
        'team_id' => $team->id, 'router_id' => $router->id, 'type' => 'apply',
        'dry_run' => false, 'diff' => ['ip-pool' => [['action' => 'create']]],
        'result' => 'Applied: ip-pool:create:hotspot-pool', 'user_id' => $owner->id,
    ]);
    ConfigRun::create([
        'team_id' => $team->id, 'router_id' => $router->id, 'type' => 'scan',
        'dry_run' => true, 'diff' => ['dns' => ['status' => 'ok']], 'result' => 'Scan complete.',
        'user_id' => $owner->id,
    ]);

    $this->actingAs($owner)
        ->get("/{$team->slug}/router/runs?type=apply")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('router/runs')
            ->has('runs.data', 1)
            ->where('runs.data.0.type', 'apply')
            ->where('runs.data.0.result', 'Applied: ip-pool:create:hotspot-pool')
        );

    $cashier = User::factory()->create();
    $team->members()->attach($cashier, ['role' => TeamRole::Cashier->value]);
    $this->actingAs($cashier)->get("/{$team->slug}/router/runs")->assertForbidden();
});

test('shifts remind-close logs once per day for long-open shifts only', function () {
    [$team, $cashier] = tenantWithUser();
    $old = CashShift::factory()->for($team)->for($cashier, 'cashier')->create([
        'opened_at' => now()->subDays(2),
    ]);
    $fresh = CashShift::factory()->for($team)->for($cashier, 'cashier')->create([
        'opened_at' => now()->subHour(),
    ]);

    $this->artisan('shifts:remind-close', ['--hours' => 12])->assertSuccessful();
    $this->artisan('shifts:remind-close', ['--hours' => 12])->assertSuccessful();

    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'shift.reminder_sent',
        'subject_type' => CashShift::class,
        'subject_id' => $old->id,
    ]);
    $this->assertDatabaseMissing('activity_logs', [
        'action' => 'shift.reminder_sent',
        'subject_id' => $fresh->id,
    ]);
    expect(ActivityLog::query()->withoutGlobalScope('tenant')->where('action', 'shift.reminder_sent')->count())->toBe(1);
});

test('admin allow-list blocks admin routes but not the public portal', function () {
    [$team, $owner] = tenantWithUser();
    config(['aldidswifi.admin_allowlist' => ['203.0.113.0/24']]);

    $this->actingAs($owner)->get("/{$team->slug}/dashboard")->assertForbidden();
    $this->get("/p/{$team->slug}")->assertOk();

    config(['aldidswifi.admin_allowlist' => ['203.0.113.0/24', '127.0.0.1']]);
    $this->actingAs($owner)->get("/{$team->slug}/dashboard")->assertOk();

    config(['aldidswifi.admin_allowlist' => []]);
    $this->actingAs($owner)->get("/{$team->slug}/dashboard")->assertOk();
});

test('payload sanitizer strips secrets and authorization objects', function () {
    $clean = PayloadSanitizer::sanitize([
        'reference' => 'PS-123',
        'amount' => 1000,
        'authorization' => ['authorization_code' => 'AUTH_xyz', 'last4' => '4242'],
        'customer' => ['email' => 'a@b.c', 'api_key' => 'sk_live_secret'],
        'nested' => ['access_token' => 'tok', 'keep' => 'yes'],
    ]);

    expect($clean)->toBe([
        'reference' => 'PS-123',
        'amount' => 1000,
        'customer' => ['email' => 'a@b.c'],
        'nested' => ['keep' => 'yes'],
    ]);
});

test('apply persists router network settings including app server ip', function () {
    [$team, $owner] = tenantWithUser();
    $router = Router::factory()->for($team)->online()->create(['driver' => 'fake']);
    app(TenantContext::class)->set($team);

    $this->actingAs($owner)
        ->post("/{$team->slug}/router/apply", [
            'dry_run' => false,
            'bridge_name' => 'bridge1',
            'lan_ports' => ['ether2'],
            'lan_ip' => '192.168.88.1/24',
            'app_server_ip' => '192.0.2.9',
        ])
        ->assertRedirect();

    expect($team->fresh()->setting('router.app_server_ip'))->toBe('192.0.2.9')
        ->and($team->fresh()->setting('router.bridge_name'))->toBe('bridge1');
});

test('logo upload via team settings route still validates types', function () {
    Storage::fake('local');
    [$team, $owner] = tenantWithUser();

    $this->actingAs($owner)
        ->post("/settings/teams/{$team->slug}/logo", [
            'logo' => UploadedFile::fake()->create('x.gif', 10, 'image/gif'),
        ])
        ->assertSessionHasErrors('logo');
});

test('metric sampler records cpu memory and ethernet totals and prunes old samples', function () {
    [$team] = tenantWithUser();
    $router = Router::factory()->for($team)->create(['driver' => 'fake']);
    app(TenantContext::class)->set($team);

    $old = RouterMetricSample::create([
        'team_id' => $team->id, 'router_id' => $router->id,
        'cpu_load' => 5, 'sampled_at' => now()->subDays(8),
    ]);

    $fake = new FakeRouterClient([
        '/system/resource' => ['cpu-load' => '23', 'total-memory' => '1000', 'free-memory' => '250'],
        '/interface/ethernet' => [
            ['name' => 'ether1', 'rx-byte' => '1000', 'tx-byte' => '500'],
            ['name' => 'ether2', 'rx-byte' => '2000', 'tx-byte' => '250'],
        ],
    ]);

    $sample = app(RouterMetricSampler::class)->sample($router, $fake);

    expect($sample)->not->toBeNull()
        ->and($sample->cpu_load)->toBe(23)
        ->and((float) $sample->memory_used_pct)->toBe(75.0)
        ->and($sample->rx_bytes)->toBe(3000)
        ->and($sample->tx_bytes)->toBe(750)
        ->and(RouterMetricSample::query()->whereKey($old->id)->exists())->toBeFalse();
});

test('health check records a metric sample and router page exposes the series', function () {
    [$team, $owner] = tenantWithUser();
    $router = Router::factory()->for($team)->online()->create(['driver' => 'fake']);
    app(TenantContext::class)->set($team);

    $this->artisan('router:health-check')->assertSuccessful();
    expect(RouterMetricSample::query()->where('router_id', $router->id)->exists())->toBeTrue();

    foreach ([0, 60, 120] as $offsetSeconds) {
        RouterMetricSample::create([
            'team_id' => $team->id, 'router_id' => $router->id,
            'cpu_load' => 10 + $offsetSeconds,
            'memory_used_pct' => 40.5,
            'rx_bytes' => 1_000_000 + $offsetSeconds * 100_000,
            'tx_bytes' => 500_000 + $offsetSeconds * 50_000,
            'sampled_at' => now()->subMinutes(10)->addSeconds($offsetSeconds),
        ]);
    }

    $this->actingAs($owner)
        ->get("/{$team->slug}/router")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('metrics')
            ->where('metrics.1.cpu', 70)
            ->where('metrics.1.rxMbps', fn ($v) => is_numeric($v) && (float) $v > 0)
        );
});

test('per-report xlsx export downloads a spreadsheet', function () {
    [$team, $owner] = tenantWithUser();

    $response = $this->actingAs($owner)->get("/{$team->slug}/reports/summary/export?format=xlsx");
    $response->assertOk();
    expect($response->headers->get('Content-Type'))
        ->toContain('spreadsheetml')
        ->and(substr($response->streamedContent(), 0, 2))->toBe('PK');
});

test('driver detector falls back to the other driver and reports total failure', function () {
    [$team] = tenantWithUser();
    $router = Router::factory()->for($team)->create(['driver' => 'rest']);

    $failing = new class extends FakeRouterClient
    {
        public function systemInfo(): array
        {
            throw new RouterException('rest down');
        }
    };

    $detected = app(RouterDriverDetector::class)->detect($router, fn ($driver) => $driver === RouterDriver::Rest
        ? $failing
        : new FakeRouterClient);

    expect($detected['driver'])->toBe(RouterDriver::BinaryApi)
        ->and($detected['info']['version'])->not->toBeEmpty();

    $none = app(RouterDriverDetector::class)->detect($router, fn () => $failing);
    expect($none['driver'])->toBeNull()
        ->and($none['error'])->toBe('rest down');
});

test('mac binding disables a voucher used from a different device, shared plans exempt', function () {
    [$team, $owner] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $team->update(['settings' => array_merge($team->settings ?? [], ['mac_binding_enabled' => true])]);
    $router = Router::factory()->for($team)->create(['driver' => 'fake']);

    $plan = Plan::factory()->for($team)->create(['shared_users' => 1]);
    $voucher = Voucher::factory()->for($team)->for($plan)->create([
        'code' => 'MACBOUND1', 'status' => VoucherStatus::Active,
        'mac_address' => 'AA:BB:CC:DD:EE:FF', 'activated_at' => now()->subHour(),
    ]);
    $sharedPlan = Plan::factory()->for($team)->create(['shared_users' => 3]);
    $sharedVoucher = Voucher::factory()->for($team)->for($sharedPlan)->create([
        'code' => 'MACSHARED', 'status' => VoucherStatus::Active,
        'mac_address' => 'AA:BB:CC:DD:EE:FF', 'activated_at' => now()->subHour(),
    ]);

    $fake = new FakeRouterClient([
        '/ip/hotspot/active' => [
            ['user' => 'MACBOUND1', 'mac-address' => '11:22:33:44:55:66'],
            ['user' => 'MACSHARED', 'mac-address' => '11:22:33:44:55:66'],
        ],
        '/ip/hotspot/user' => [],
        '/tool/user-manager/session' => [],
        '/tool/user-manager/user' => [],
    ]);

    $counts = app(RouterSessionSyncService::class)->sync($router, $fake);

    expect($counts['mac_mismatch_disabled'])->toBe(1)
        ->and($voucher->fresh()->status)->toBe(VoucherStatus::Disabled)
        ->and($sharedVoucher->fresh()->status)->toBe(VoucherStatus::Active);

    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'voucher.mac_mismatch_disabled',
        'subject_id' => $voucher->id,
    ]);
});

test('long-range reports read daily summaries when coverage is complete', function () {
    [$team, $owner] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create(['name' => 'Summary Plan']);

    $makeSale = function (string $when, float $total) use ($team, $plan) {
        $sale = Sale::factory()->for($team)->create([
            'status' => SaleStatus::Paid,
            'channel' => 'pos',
            'total' => $total, 'discount' => 50, 'tax' => 25,
        ]);
        $sale->forceFill(['created_at' => $when])->saveQuietly();
        $sale->payments()->create([
            'team_id' => $team->id, 'method' => 'cash', 'amount' => $total,
            'fee' => 10, 'status' => 'confirmed', 'reference' => 'REF-'.$sale->id,
        ]);
        $sale->items()->create([
            'team_id' => $team->id, 'plan_id' => $plan->id, 'voucher_id' => null,
            'qty' => 1, 'unit_price' => $total, 'line_total' => $total,
        ]);

        return $sale;
    };

    $makeSale(now()->subDays(40)->toDateTimeString(), 1000);
    $makeSale(now()->toDateTimeString(), 2000);

    $service = app(DailySalesSummaryService::class);
    $service->rebuild($team, now()->subDays(40));
    $service->rebuild($team, now());

    $reports = app(SalesReportService::class);
    $summary = $reports->summary($team, now()->subDays(40), now());

    expect($summary['gross'])->toBe('3000.00')
        ->and($summary['discounts'])->toBe('100.00')
        ->and($summary['tax'])->toBe('50.00')
        ->and($summary['fees'])->toBe('20.00')
        ->and($summary['count'])->toBe(2);

    $byMethod = $reports->byMethod($team, now()->subDays(40), now());
    expect($byMethod[0]['method'])->toBe('cash')
        ->and($byMethod[0]['amount'])->toBe('3000.00');

    $byPlan = $reports->byPlan($team, now()->subDays(40), now());
    expect($byPlan[0]['plan_name'])->toBe('Summary Plan')
        ->and($byPlan[0]['revenue'])->toBe('3000.00');

    // Short ranges still read raw sales.
    $short = $reports->summary($team, now(), now());
    expect($short['gross'])->toBe('2000.00');
});

test('scheduled email report sends yesterday summary to configured recipients', function () {
    [$team, $owner] = tenantWithUser();
    $team->update(['settings' => array_merge($team->settings ?? [], [
        'report_email_enabled' => true,
        'report_email_recipients' => 'owner@example.com, manager@example.com',
    ])]);

    $sale = Sale::factory()->for($team)->create([
        'status' => SaleStatus::Paid, 'total' => 750,
    ]);
    $sale->forceFill(['created_at' => now()->subDay()->toDateTimeString()])->saveQuietly();

    Mail::fake();
    $this->artisan('reports:email')->assertSuccessful();

    Mail::assertSent(DailySalesReportMail::class, fn ($mail) => $mail->hasTo('owner@example.com') && $mail->hasTo('manager@example.com'));
    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'report.email_sent',
        'subject_id' => $team->id,
    ]);

    // Invalid recipient is rejected by the settings endpoint.
    $this->actingAs($owner)
        ->post("/{$team->slug}/reports/email-settings", [
            'enabled' => true, 'recipients' => 'not-an-email',
        ])
        ->assertSessionHasErrors('recipients');
});

test('session sync records hourly peaks and the dashboard shapes them', function () {
    [$team, $owner] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $router = Router::factory()->for($team)->create(['driver' => 'fake']);
    $plan = Plan::factory()->for($team)->create();
    Voucher::factory()->for($team)->for($plan)->create([
        'code' => 'PEAK0001', 'status' => VoucherStatus::Sold,
    ]);

    $fake = new FakeRouterClient([
        '/ip/hotspot/active' => [['user' => 'PEAK0001', 'mac-address' => 'AA:BB:CC:DD:EE:FF']],
        '/ip/hotspot/user' => [],
        '/tool/user-manager/session' => [],
        '/tool/user-manager/user' => [],
    ]);

    app(RouterSessionSyncService::class)->sync($router, $fake);

    $row = HourlyActiveSession::query()
        ->where('team_id', $team->id)
        ->where('hour', now()->startOfHour())
        ->first();
    expect($row)->not->toBeNull()
        ->and($row->active_count)->toBeGreaterThanOrEqual(1);

    HourlyActiveSession::create([
        'team_id' => $team->id, 'router_id' => $router->id,
        'hour' => now()->startOfDay()->addHours(14), 'active_count' => 9,
    ]);

    $this->actingAs($owner)
        ->get("/{$team->slug}/dashboard")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('stats.peakHours', 24)
            ->where('stats.peakHours.14.peak', 9)
        );
});

test('health check emails configured recipients once when a router goes offline', function () {
    [$team, $owner] = tenantWithUser();
    $team->update(['settings' => array_merge($team->settings ?? [], [
        'report_email_recipients' => 'owner@example.com',
    ])]);
    $router = Router::factory()->for($team)->online()->create(['driver' => 'fake']);

    $failing = new class extends FakeRouterClient
    {
        public function systemInfo(): array
        {
            throw new RouterException('connection refused');
        }
    };
    $factory = new class($failing) extends RouterClientFactory
    {
        public function __construct(protected FakeRouterClient $client) {}

        public function make(Router $router): RouterClient
        {
            return $this->client;
        }
    };
    $this->app->instance(RouterClientFactory::class, $factory);

    Mail::fake();

    $this->artisan('router:health-check')->assertSuccessful();
    $this->artisan('router:health-check')->assertSuccessful();

    expect($router->fresh()->status->value)->toBe('offline');

    Mail::assertSent(RouterOfflineMail::class, fn ($mail) => $mail->hasTo('owner@example.com'));
    // Transition-only: exactly one alert across both runs.
    Mail::assertSentCount(1);

    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'router.offline_alert_sent',
        'subject_id' => $router->id,
    ]);
});

test('health check staggers router order by minute rotation', function () {
    $hosts = [];
    foreach (range(1, 3) as $i) {
        [$team] = tenantWithUser();
        Router::factory()->for($team)->online()->create([
            'driver' => 'fake', 'host' => "10.0.0.{$i}",
        ]);
        $hosts[] = "10.0.0.{$i}";
    }

    $this->travelTo(now()->setTime(12, 5));

    Artisan::call('router:health-check');
    $output = Artisan::output();
    $lines = collect(explode("\n", $output))->filter(fn ($l) => str_contains($l, ': online'))->values();

    // Minute 5 with 3 routers rotates by 2: third router first.
    expect($lines)->not->toBeEmpty()
        ->and($lines[0])->toContain('10.0.0.3:')
        ->and($lines[1])->toContain('10.0.0.1:');
});

test('dashboard session trend series is zero-filled over 24 hourly buckets', function () {
    [$team, $owner] = tenantWithUser();
    $router = Router::factory()->for($team)->create();
    HourlyActiveSession::create([
        'team_id' => $team->id, 'router_id' => $router->id,
        'hour' => now()->subHour()->startOfHour(), 'active_count' => 4,
    ]);
    HourlyActiveSession::create([
        'team_id' => $team->id, 'router_id' => $router->id,
        'hour' => now()->startOfHour(), 'active_count' => 7,
    ]);

    $this->actingAs($owner)
        ->get("/{$team->slug}/dashboard")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('stats.sessionTrend', 24)
            ->where('stats.sessionTrend.23.peak', 7)
            ->where('stats.sessionTrend.22.peak', 4)
            ->where('stats.sessionTrend.0.peak', 0)
        );
});

test('platform tenants page shows per-tenant and total active sessions', function () {
    [$team] = tenantWithUser();
    TenantSetting::put($team->id, 'last_active_sessions', '7');

    $admin = User::factory()->platformAdmin()->create();

    $this->actingAs($admin)
        ->get('/platform/tenants')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('totals.activeSessions', 7)
        );

    // The tenant row itself carries the count.
    $response = $this->actingAs($admin)->get('/platform/tenants');
    $tenant = collect($response->original->getData()['page']['props']['tenants'])
        ->firstWhere('slug', $team->slug);
    expect($tenant['activeSessions'])->toBe(7);
});
