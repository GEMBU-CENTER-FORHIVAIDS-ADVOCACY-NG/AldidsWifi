<?php

use App\Concerns\BelongsToTenant;
use App\Models\ActivityLog;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\ConfigComponent;
use App\Models\ConfigRun;
use App\Models\Customer;
use App\Models\DailySalesSummary;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\PrintJob;
use App\Models\PrintTemplate;
use App\Models\Reseller;
use App\Models\ResellerTransaction;
use App\Models\Router;
use App\Models\RouterSnapshot;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBatch;
use App\Services\VoucherService;
use App\Support\TenantContext;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

test('tenant scoped queries only return own tenant rows', function () {
    [$teamA, $userA] = tenantWithUser();
    [$teamB] = tenantWithUser();

    Plan::factory()->for($teamA)->create();
    Plan::factory()->for($teamB)->create();

    app(TenantContext::class)->run($teamA, function () use ($teamA) {
        expect(Plan::query()->count())->toBe(1)
            ->and(Plan::query()->first()->team_id)->toBe($teamA->id);
    });
});

test('user cannot access another tenants admin pages', function () {
    [$teamA, $userA] = tenantWithUser();
    [$teamB] = tenantWithUser();

    $this->actingAs($userA)
        ->get("/{$teamB->slug}/plans")
        ->assertForbidden();
});

test('plan index only lists own tenant plans', function () {
    [$teamA, $userA] = tenantWithUser();
    [$teamB] = tenantWithUser();

    $planA = Plan::factory()->for($teamA)->create(['name' => 'Alpha Plan']);
    Plan::factory()->for($teamB)->create(['name' => 'Beta Plan']);

    $this->actingAs($userA)
        ->get("/{$teamA->slug}/plans")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('plans/index')
            ->has('plans', 1)
            ->where('plans.0.name', 'Alpha Plan')
            ->where('plans.0.id', $planA->id),
        );
});

test('cross tenant plan update returns 404', function () {
    [$teamA, $userA] = tenantWithUser();
    [$teamB] = tenantWithUser();

    $planB = Plan::factory()->for($teamB)->create();

    $this->actingAs($userA)
        ->patch("/{$teamA->slug}/plans/{$planB->id}", [
            'name' => 'Hijacked',
            'price' => 1,
        ])
        ->assertNotFound();

    expect($planB->fresh()->name)->not->toBe('Hijacked');
});

test('same voucher code can exist in two tenants', function () {
    [$teamA, $userA] = tenantWithUser();
    [$teamB, $userB] = tenantWithUser();

    $planA = Plan::factory()->for($teamA)->create();
    $planB = Plan::factory()->for($teamB)->create();

    Voucher::create([
        'team_id' => $teamA->id, 'plan_id' => $planA->id, 'code' => 'SAME1234', 'status' => 'unused',
    ]);
    Voucher::create([
        'team_id' => $teamB->id, 'plan_id' => $planB->id, 'code' => 'SAME1234', 'status' => 'unused',
    ]);

    expect(Voucher::query()->withoutGlobalScope('tenant')->where('code', 'SAME1234')->count())->toBe(2);
});

test('suspended tenant is read-only for tenant users', function () {
    [$team, $user] = tenantWithUser();
    $team->update(['status' => 'suspended']);

    $this->actingAs($user)
        ->get("/{$team->slug}/plans")
        ->assertOk();

    $this->actingAs($user)
        ->post("/{$team->slug}/plans", ['name' => 'Nope', 'price' => 100])
        ->assertForbidden();
});

test('every tenant-owned model uses the BelongsToTenant trait', function () {
    $models = [
        Router::class,
        RouterSnapshot::class,
        ConfigComponent::class,
        ConfigRun::class,
        Plan::class,
        VoucherBatch::class,
        Voucher::class,
        Customer::class,
        Sale::class,
        SaleItem::class,
        Payment::class,
        PaymentGateway::class,
        CashShift::class,
        CashMovement::class,
        PrintTemplate::class,
        PrintJob::class,
        Reseller::class,
        ResellerTransaction::class,
        Expense::class,
        DailySalesSummary::class,
        TenantSetting::class,
        ActivityLog::class,
    ];

    foreach ($models as $model) {
        expect(in_array(BelongsToTenant::class, class_uses_recursive($model), true))
            ->toBeTrue("{$model} must use BelongsToTenant");
    }
});

test('owner can update per-tenant settings', function () {
    [$team, $user] = tenantWithUser();

    $this->actingAs($user)
        ->patch(route('teams.update', ['team' => $team->slug]), [
            'name' => $team->name,
            'currency' => 'ghs',
            'timezone' => 'Africa/Accra',
            'tax_pct' => 5,
            'support_phone' => '0302000000',
            'transfer_requires_confirmation' => '1',
        ])
        ->assertRedirect(route('teams.edit', ['team' => $team->slug]));

    $team->refresh();
    expect($team->currency)->toBe('GHS')
        ->and($team->timezone)->toBe('Africa/Accra')
        ->and($team->setting('tax_pct'))->toBe(5)
        ->and($team->setting('support_phone'))->toBe('0302000000')
        ->and($team->setting('transfer_requires_confirmation'))->toBeTrue();
});

test('platform admin guard rejects non platform users', function () {
    [, $user] = tenantWithUser();

    $this->actingAs($user)->get('/platform/tenants')->assertForbidden();
});

test('platform admin can impersonate a tenant user with a visible banner and stop cleanly', function () {
    [$team, $target] = tenantWithUser();
    $admin = User::factory()->platformAdmin()->create(['name' => 'Super Admin']);

    $this->actingAs($admin)
        ->post("/platform/impersonate/{$target->id}")
        ->assertRedirect();

    // Session now acts as the target; banner prop is present.
    $this->get("/{$team->slug}/dashboard")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('impersonation.adminName', 'Super Admin')
            ->where('impersonation.targetName', $target->name)
        );

    $this->post('/platform/impersonation/stop')->assertRedirect('/platform/tenants');

    $this->get('/platform/tenants')->assertOk();

    $this->assertDatabaseHas('activity_logs', [
        'user_id' => $admin->id,
        'action' => 'platform.impersonate.start',
    ]);
    $this->assertDatabaseHas('activity_logs', [
        'user_id' => $admin->id,
        'action' => 'platform.impersonate.stop',
    ]);
});

test('non platform users cannot impersonate and admins cannot be impersonated', function () {
    [$team, $target] = tenantWithUser();
    $admin = User::factory()->platformAdmin()->create();

    $this->actingAs($target)
        ->post("/platform/impersonate/{$target->id}")
        ->assertForbidden();

    $this->actingAs($admin)
        ->post("/platform/impersonate/{$admin->id}")
        ->assertForbidden();
});

test('platform onboarding wizard creates tenant owner router plan and gateway', function () {
    $admin = User::factory()->platformAdmin()->create();

    $this->actingAs($admin)
        ->post('/platform/tenants', [
            'tenant_name' => 'New Biz Ltd',
            'status' => 'trial',
            'currency' => 'NGN',
            'timezone' => 'Africa/Lagos',
            'owner_name' => 'New Owner',
            'owner_email' => 'owner@newbiz.test',
            'owner_password' => 'password123',
            'router_host' => '10.100.88.2',
            'router_port' => 8728,
            'router_driver' => 'binary_api',
            'router_username' => 'app-api',
            'router_password' => 'router-secret',
            'router_use_ssl' => false,
            'plan_name' => '1GB',
            'plan_price' => 500,
            'plan_rate' => '1M/1M',
            'paystack_secret' => 'sk_test_onboard1234abcd',
        ])
        ->assertRedirect('/platform/tenants');

    $team = Team::where('name', 'New Biz Ltd')->first();
    expect($team)->not->toBeNull()
        ->and($team->currency)->toBe('NGN');
    $this->assertDatabaseHas('users', ['email' => 'owner@newbiz.test', 'current_team_id' => $team->id]);
    $this->assertDatabaseHas('routers', ['team_id' => $team->id, 'host' => '10.100.88.2', 'driver' => 'binary_api']);
    $this->assertDatabaseHas('plans', ['team_id' => $team->id, 'name' => '1GB', 'price' => '500.00']);
    $gateway = PaymentGateway::query()->where('team_id', $team->id)->first();
    expect($gateway->secret_key)->toBe('sk_test_onboard1234abcd');
});

test('staff limit blocks invitation acceptance beyond the cap', function () {
    [$team, $owner] = tenantWithUser();
    $team->update(['limits' => ['max_staff' => 1]]);

    $invited = User::factory()->create(['email' => 'invited-limit@example.com']);
    $invitation = TeamInvitation::factory()->create([
        'team_id' => $team->id,
        'email' => 'invited-limit@example.com',
        'invited_by' => $owner->id,
    ]);

    $this->actingAs($invited)
        ->post(route('invitations.accept', $invitation))
        ->assertStatus(422);
});

test('voucher limit blocks batch generation beyond the cap', function () {
    [$team, $owner] = tenantWithUser();
    $team->update(['limits' => ['max_vouchers' => 2]]);
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create();

    app(VoucherService::class)->generateBatch($team, $plan, $owner, 3);
})->throws(ValidationException::class);

test('platform admin can list tenants and suspend one', function () {
    [$team] = tenantWithUser();
    $admin = User::factory()->platformAdmin()->create();

    $this->actingAs($admin)
        ->get('/platform/tenants')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('platform/tenants'));

    $this->actingAs($admin)
        ->patch("/platform/tenants/{$team->id}", ['status' => 'suspended'])
        ->assertRedirect();

    expect($team->fresh()->status->value)->toBe('suspended');
});
