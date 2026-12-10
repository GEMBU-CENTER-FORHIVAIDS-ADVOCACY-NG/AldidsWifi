<?php

use App\Enums\SaleStatus;
use App\Enums\TeamRole;
use App\Models\Customer;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\Sale;
use App\Models\User;
use App\Models\Voucher;
use App\Services\PosSaleService;
use App\Support\TenantContext;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

test('customers index lists paid purchases and total spent, searchable by phone', function () {
    [$team, $owner] = tenantWithUser();
    $customer = Customer::factory()->for($team)->create([
        'name' => 'Ada Buyer', 'phone' => '08031234567',
    ]);
    Customer::factory()->for($team)->create(['name' => 'Other Person', 'phone' => '08099999999']);

    $sale = Sale::factory()->for($team)->for($customer, 'customer')->create([
        'status' => SaleStatus::Paid, 'total' => 2500,
    ]);
    Sale::factory()->for($team)->for($customer, 'customer')->create([
        'status' => SaleStatus::Void, 'total' => 9999,
    ]);

    $this->actingAs($owner)
        ->get("/{$team->slug}/customers?q=0803123")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('customers/index')
            ->has('customers.data', 1)
            ->where('customers.data.0.name', 'Ada Buyer')
            ->where('customers.data.0.purchasesCount', 1)
            ->where('customers.data.0.spent', '2500.00')
        );

    expect($sale->customer_id)->toBe($customer->id);
});

test('customer show displays purchase history and isolates tenants', function () {
    [$team, $owner] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create(['name' => '2GB Plan']);
    $customer = Customer::factory()->for($team)->create(['name' => 'History User']);
    $voucher = Voucher::factory()->for($team)->for($plan)->create(['code' => 'HIST0001']);
    $sale = Sale::factory()->for($team)->for($customer, 'customer')->create([
        'receipt_no' => 'R-000777', 'total' => 1500,
    ]);
    $sale->items()->create([
        'team_id' => $team->id, 'plan_id' => $plan->id, 'voucher_id' => $voucher->id,
        'qty' => 1, 'unit_price' => 1500, 'line_total' => 1500,
    ]);

    $this->actingAs($owner)
        ->get("/{$team->slug}/customers/{$customer->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('customers/show')
            ->where('customer.name', 'History User')
            ->has('sales', 1)
            ->where('sales.0.receiptNo', 'R-000777')
            ->where('sales.0.items.0.code', 'HIST0001')
            ->where('sales.0.items.0.plan', '2GB Plan')
        );

    [$otherTeam] = tenantWithUser();
    $foreign = Customer::factory()->for($otherTeam)->create();

    $this->actingAs($owner)
        ->get("/{$team->slug}/customers/{$foreign->id}")
        ->assertNotFound();
});

test('blacklisting requires a reason and un-blacklisting clears it', function () {
    [$team, $owner] = tenantWithUser();
    $customer = Customer::factory()->for($team)->create(['phone' => '08030000000']);

    $this->actingAs($owner)
        ->patch("/{$team->slug}/customers/{$customer->id}", ['blacklisted' => true])
        ->assertSessionHasErrors('blacklist_reason');
    expect($customer->fresh()->blacklisted)->toBeFalse();

    $this->actingAs($owner)
        ->patch("/{$team->slug}/customers/{$customer->id}", [
            'blacklisted' => true,
            'blacklist_reason' => 'Repeated chargebacks',
        ])
        ->assertRedirect();

    expect($customer->fresh()->blacklisted)->toBeTrue()
        ->and($customer->fresh()->blacklist_reason)->toBe('Repeated chargebacks');
    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'customer.blacklisted',
        'subject_id' => $customer->id,
    ]);

    $this->actingAs($owner)
        ->patch("/{$team->slug}/customers/{$customer->id}", ['blacklisted' => false])
        ->assertRedirect();

    expect($customer->fresh()->blacklisted)->toBeFalse()
        ->and($customer->fresh()->blacklist_reason)->toBeNull();
});

test('cashiers and viewers cannot open the customers page', function () {
    [$team] = tenantWithUser();
    Customer::factory()->for($team)->create();

    $cashier = User::factory()->create();
    $team->members()->attach($cashier, ['role' => TeamRole::Cashier->value]);

    $this->actingAs($cashier)
        ->get("/{$team->slug}/customers")
        ->assertForbidden();
});

test('blacklisted customer is blocked at POS and on the portal', function () {
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create(['price' => 1000]);
    $customer = Customer::factory()->for($team)->create([
        'phone' => '08031112222', 'blacklisted' => true, 'blacklist_reason' => 'Fraud review',
    ]);

    expect(fn () => app(PosSaleService::class)->create(
        $team,
        $cashier,
        [['plan_id' => $plan->id, 'qty' => 1]],
        [['method' => 'cash', 'amount' => 1000]],
        customerData: ['name' => 'Blocked Buyer', 'phone' => '08031112222'],
    ))->toThrow(ValidationException::class);

    $this->assertDatabaseMissing('sales', ['customer_id' => $customer->id]);

    // POS lookup flags the blacklist so staff see it before submitting.
    $lookup = $this->actingAs($cashier)
        ->getJson("/{$team->slug}/pos/customers/lookup?phone=08031112222");
    $lookup->assertOk()
        ->assertJsonPath('blacklisted', true)
        ->assertJsonPath('blacklistReason', 'Fraud review');

    PaymentGateway::factory()->for($team)->create(['enabled' => true]);

    $this->post("/p/{$team->slug}/purchase", [
        'provider' => 'paystack',
        'plan_id' => $plan->id,
        'qty' => 1,
        'name' => 'Blocked Buyer',
        'phone' => '08031112222',
    ])->assertSessionHasErrors('provider');

    $this->assertDatabaseMissing('sales', ['team_id' => $team->id, 'channel' => 'portal']);
});
