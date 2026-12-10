<?php

use App\Enums\SaleChannel;
use App\Enums\TeamRole;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Sale;
use App\Models\User;
use App\Services\ResellerSaleService;
use App\Services\ResellerWalletService;
use App\Support\TenantContext;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

function resellerTeam(float $discount = 10, float $balance = 0, float $credit = 0): array
{
    [$team, $owner] = tenantWithUser();
    app(TenantContext::class)->set($team);

    $reseller = Reseller::create([
        'team_id' => $team->id,
        'name' => 'Agent Ada',
        'phone' => '08030000000',
        'discount_pct' => $discount,
        'commission_pct' => 0,
        'wallet_balance' => $balance,
        'credit_limit' => $credit,
        'status' => 'active',
    ]);

    return [$team, $owner, $reseller];
}

test('wallet topup and payout maintain the ledger balance', function () {
    [, $owner, $reseller] = resellerTeam();
    $wallet = app(ResellerWalletService::class);

    $wallet->topup($reseller, 1000, $owner, 'REF1');
    expect($reseller->fresh()->wallet_balance)->toBe('1000.00')
        ->and($reseller->transactions()->first()->balance_after)->toBe('1000.00');

    $wallet->payout($reseller, 250, $owner);
    expect($reseller->fresh()->wallet_balance)->toBe('750.00');
});

test('wallet payout beyond balance plus credit is rejected', function () {
    [, $owner, $reseller] = resellerTeam(balance: 100, credit: 50);

    app(ResellerWalletService::class)->payout($reseller, 200, $owner);
})->throws(ValidationException::class);

test('reseller sale applies discount charges the wallet and creates vouchers', function () {
    [$team, $owner, $reseller] = resellerTeam(discount: 10, balance: 2000);
    $plan = Plan::factory()->for($team)->create(['price' => 1000, 'active' => true]);

    $result = app(ResellerSaleService::class)->sell($team, $reseller, $owner, [
        ['plan_id' => $plan->id, 'qty' => 2],
    ]);

    expect($result['sale']->channel)->toBe(SaleChannel::Reseller)
        ->and($result['sale']->total)->toBe('1800.00')
        ->and($result['sale']->discount)->toBe('200.00')
        ->and($result['vouchers'])->toHaveCount(2)
        ->and($reseller->fresh()->wallet_balance)->toBe('200.00')
        ->and($reseller->transactions()->where('type', 'purchase')->first()->amount)->toBe('-1800.00');
});

test('reseller sale fails cleanly when the wallet cannot cover it', function () {
    [$team, $owner, $reseller] = resellerTeam(discount: 0, balance: 100);
    $plan = Plan::factory()->for($team)->create(['price' => 1000, 'active' => true]);

    try {
        app(ResellerSaleService::class)->sell($team, $reseller, $owner, [
            ['plan_id' => $plan->id, 'qty' => 1],
        ]);
        $this->fail('Expected validation exception');
    } catch (ValidationException) {
        // expected
    }

    expect(Sale::query()->where('team_id', $team->id)->count())->toBe(0)
        ->and($reseller->fresh()->wallet_balance)->toBe('100.00');
});

test('admin creates a reseller with a login and tops up the wallet', function () {
    [$team, $owner] = tenantWithUser();

    $this->actingAs($owner)
        ->post("/{$team->slug}/resellers", [
            'name' => 'Agent Bola',
            'phone' => '08050000000',
            'email' => 'bola@reseller.test',
            'password' => 'password123',
            'discount_pct' => 15,
            'credit_limit' => 500,
        ])
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Reseller created'));

    $reseller = Reseller::query()->where('team_id', $team->id)->first();
    expect($reseller->user_id)->not->toBeNull()
        ->and($reseller->user->email)->toBe('bola@reseller.test')
        ->and($reseller->user->belongsToTeam($team))->toBeTrue()
        ->and($reseller->user->teamRole($team))->toBe(TeamRole::Reseller);

    $this->actingAs($owner)
        ->post("/{$team->slug}/resellers/{$reseller->id}/topup", ['amount' => 3000])
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Topped up'));

    expect($reseller->fresh()->wallet_balance)->toBe('3000.00');
});

test('reseller portal shows balance desks and sells from wallet, dashboard redirects there', function () {
    [$team, $owner, $reseller] = resellerTeam(discount: 0, balance: 5000);
    $plan = Plan::factory()->for($team)->create(['price' => 500, 'active' => true]);

    $agent = User::factory()->create(['email' => 'agent@portal.test']);
    $team->members()->attach($agent, ['role' => TeamRole::Reseller->value]);
    $agent->switchTeam($team);
    $reseller->update(['user_id' => $agent->id]);

    // Dashboard redirects resellers to their portal.
    $this->actingAs($agent)
        ->get("/{$team->slug}/dashboard")
        ->assertRedirect("/{$team->slug}/reseller");

    $this->actingAs($agent)
        ->get("/{$team->slug}/reseller")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('reseller/portal')
            ->where('reseller.walletBalance', '5000.00')
        );

    $this->actingAs($agent)
        ->post("/{$team->slug}/reseller/sell", [
            'items' => [['plan_id' => $plan->id, 'qty' => 2]],
        ])
        ->assertRedirect();

    expect($reseller->fresh()->wallet_balance)->toBe('4000.00')
        ->and(Sale::query()->where('reseller_id', $reseller->id)->count())->toBe(1);

    // Statement page renders for managers.
    $this->actingAs($owner)
        ->get("/{$team->slug}/resellers/{$reseller->id}/statement")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('resellers/statement'));
});

test('cashier cannot manage resellers', function () {
    [$team, $owner] = tenantWithUser();
    $cashier = User::factory()->create();
    $team->members()->attach($cashier, ['role' => TeamRole::Cashier->value]);

    $this->actingAs($cashier)
        ->get("/{$team->slug}/resellers")
        ->assertForbidden();
});
