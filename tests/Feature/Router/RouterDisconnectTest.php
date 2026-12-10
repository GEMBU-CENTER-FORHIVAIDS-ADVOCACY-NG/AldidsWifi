<?php

use App\Enums\RouterStatus;
use App\Enums\TeamRole;
use App\Enums\VoucherStatus;
use App\Jobs\ProvisionVoucherOnRouter;
use App\Models\ActivityLog;
use App\Models\CashShift;
use App\Models\Customer;
use App\Models\DailySalesSummary;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\PrintTemplate;
use App\Models\Router;
use App\Models\RouterSnapshot;
use App\Models\Sale;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Voucher;
use App\Router\FakeRouterClient;
use App\Router\RouterException;
use App\Services\RouterConfigApplier;
use App\Services\RouterProvisioner;
use App\Services\RouterSessionSyncService;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

function disconnectTeam(): array
{
    [$team, $owner] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $router = Router::factory()->for($team)->online()->create(['driver' => 'fake']);
    $plan = Plan::factory()->for($team)->create();

    return [$team, $owner, $router, $plan];
}

test('disconnect pauses health checks sync provisioning and applies until reconnected', function () {
    [$team, $owner, $router, $plan] = disconnectTeam();
    $voucher = Voucher::factory()->for($team)->for($plan)->sold()->create([
        'code' => 'DISCONN01', 'status' => VoucherStatus::Sold,
    ]);

    $this->actingAs($owner)
        ->post("/{$team->slug}/router/disconnect")
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Router disconnected'));

    expect($router->fresh()->disconnected_at)->not->toBeNull()
        ->and($router->fresh()->status)->toBe(RouterStatus::Offline);

    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'router.disconnected',
        'subject_id' => $router->id,
    ]);

    // Health check skips disconnected routers (status stays offline,
    // even though the fake router would answer).
    $this->artisan('router:health-check')->assertSuccessful();
    expect($router->fresh()->status)->toBe(RouterStatus::Offline);

    // Provisioning is paused and does not queue retries.
    expect(app(RouterProvisioner::class)->provision($voucher->fresh()))->toBeFalse();

    // Session sync is a no-op while disconnected.
    $fake = new FakeRouterClient([
        '/ip/hotspot/active' => [['user' => 'DISCONN01', 'mac-address' => 'AA:BB:CC:DD:EE:FF']],
        '/ip/hotspot/user' => [],
        '/tool/user-manager/session' => [],
        '/tool/user-manager/user' => [],
    ]);
    $counts = app(RouterSessionSyncService::class)->sync($router->fresh(), $fake);
    expect($counts['checked'])->toBe(0)
        ->and($voucher->fresh()->status)->toBe(VoucherStatus::Sold);

    // Applies are refused outright.
    try {
        app(RouterConfigApplier::class)->apply($router->fresh(), $owner, [], dryRun: false, client: $fake);
        $this->fail('Expected apply to refuse a disconnected router.');
    } catch (RouterException $e) {
        expect($e->getMessage())->toContain('disconnected');
    }

    // Reconnect clears the pause and re-verifies the connection.
    $this->actingAs($owner)
        ->post("/{$team->slug}/router/reconnect")
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'reconnected'));

    expect($router->fresh()->disconnected_at)->toBeNull()
        ->and($router->fresh()->status)->toBe(RouterStatus::Online);
});

test('reconnect queues provisioning for vouchers sold while disconnected', function () {
    [$team, $owner, $router, $plan] = disconnectTeam();
    $voucher = Voucher::factory()->for($team)->for($plan)->sold()->create([
        'code' => 'WHILEPAUSED', 'status' => VoucherStatus::Sold, 'router_user_id' => null,
    ]);

    $this->actingAs($owner)->post("/{$team->slug}/router/disconnect")->assertRedirect();

    Queue::fake();
    $this->actingAs($owner)
        ->post("/{$team->slug}/router/reconnect")
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Provisioning 1 voucher(s)'));

    Queue::assertPushed(ProvisionVoucherOnRouter::class, fn ($job) => $job->voucherId === $voucher->id && $job->action === 'provision');
});

test('removing a router deletes its record and cascades snapshots but keeps the audit trail', function () {
    [$team, $owner, $router] = disconnectTeam();
    $snapshot = $router->snapshots()->create([
        'team_id' => $team->id, 'type' => 'export', 'payload' => '# export', 'taken_at' => now(),
    ]);

    $this->actingAs($owner)
        ->delete("/{$team->slug}/router")
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Router removed'));

    expect(Router::query()->whereKey($router->id)->exists())->toBeFalse()
        ->and(RouterSnapshot::query()->whereKey($snapshot->id)->exists())->toBeFalse();

    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'router.removed',
    ]);
});

test('removing a router truncates all of the tenant records but leaves other tenants intact', function () {
    [$team, $owner, $router, $plan] = disconnectTeam();

    $voucher = Voucher::factory()->for($team)->for($plan)->create();
    $customer = Customer::factory()->for($team)->create();
    $sale = Sale::factory()->for($team)->for($customer, 'customer')->create();
    $sale->items()->create([
        'team_id' => $team->id, 'plan_id' => $plan->id, 'voucher_id' => $voucher->id,
        'qty' => 1, 'unit_price' => $plan->price, 'line_total' => $plan->price,
    ]);
    $sale->payments()->create([
        'team_id' => $team->id, 'method' => 'cash', 'amount' => $plan->price,
        'fee' => 0, 'status' => 'confirmed', 'reference' => 'WIPE-1',
    ]);
    CashShift::factory()->for($team)->for($owner, 'cashier')->create();
    PrintTemplate::factory()->for($team)->create();
    PaymentGateway::factory()->for($team)->create();
    DailySalesSummary::create([
        'team_id' => $team->id, 'date' => today(), 'channel' => 'pos', 'method' => 'cash',
        'qty' => 1, 'gross' => 100, 'discounts' => 0, 'tax' => 0, 'fees' => 0, 'net' => 100,
    ]);
    TenantSetting::put($team->id, 'last_active_sessions', '3');
    $team->update(['settings' => ['ssid' => 'WipeWiFi'], 'receipt_counter' => 42]);

    [$otherTeam, $otherOwner] = tenantWithUser();
    $otherPlan = Plan::factory()->for($otherTeam)->create();
    $otherSale = Sale::factory()->for($otherTeam)->create();

    $this->actingAs($owner)
        ->delete("/{$team->slug}/router")
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'all tenant records deleted'));

    foreach (['plans', 'vouchers', 'voucher_batches', 'sales', 'sale_items', 'payments', 'customers', 'cash_shifts', 'cash_movements', 'print_templates', 'print_jobs', 'print_pdf_jobs', 'payment_gateways', 'daily_sales_summaries', 'expenses', 'resellers', 'reseller_transactions', 'router_snapshots', 'config_components', 'config_runs', 'router_metric_samples', 'hourly_active_sessions', 'team_invitations', 'settings'] as $table) {
        expect(DB::table($table)->where('team_id', $team->id)->count())
            ->toBe(0, "table {$table} should be empty for the wiped tenant");
    }

    expect($team->fresh()->settings)->toBeNull()
        ->and($team->fresh()->receipt_counter)->toBe(0)
        ->and(DB::table('plans')->where('id', $otherPlan->id)->value('team_id'))->toBe($otherTeam->id)
        ->and(DB::table('sales')->where('id', $otherSale->id)->value('team_id'))->toBe($otherTeam->id);

    // Only the removal audit entry survives the wipe.
    $logs = ActivityLog::query()->withoutGlobalScope('tenant')->where('team_id', $team->id)->get();
    expect($logs)->toHaveCount(1)
        ->and($logs->first()->action)->toBe('router.removed')
        ->and($logs->first()->meta['host'])->toBe($router->host)
        ->and($logs->first()->meta['deleted']['sales'])->toBe(1);
});

test('cashiers cannot disconnect reconnect or remove the router', function () {
    [$team, $owner, $router] = disconnectTeam();

    $cashier = User::factory()->create();
    $team->members()->attach($cashier, ['role' => TeamRole::Cashier->value]);

    $this->actingAs($cashier)->post("/{$team->slug}/router/disconnect")->assertForbidden();
    $this->actingAs($cashier)->post("/{$team->slug}/router/reconnect")->assertForbidden();
    $this->actingAs($cashier)->delete("/{$team->slug}/router")->assertForbidden();

    expect($router->fresh())->not->toBeNull();
});
