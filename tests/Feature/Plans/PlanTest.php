<?php

use App\Enums\TeamPermission;
use App\Enums\TeamRole;
use App\Models\Plan;
use App\Models\User;

test('owner can create and update plans', function () {
    [$team, $user] = tenantWithUser();

    $this->actingAs($user)
        ->post("/{$team->slug}/plans", [
            'name' => '2 Hour Ticket',
            'price' => 500,
            'duration_minutes' => 120,
            'upload_rate' => '1M',
            'download_rate' => '5M',
            'validity_days' => 1,
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('plans', [
        'team_id' => $team->id,
        'name' => '2 Hour Ticket',
        'rate_limit' => '1M/5M',
        'router_profile_name' => '2-hour-ticket-profile',
        'duration_minutes' => 120,
    ]);

    $plan = Plan::query()->withoutGlobalScope('tenant')->first();

    $this->actingAs($user)
        ->patch("/{$team->slug}/plans/{$plan->id}", [
            'name' => '3 Hour Ticket',
            'price' => 700,
            'duration_minutes' => 180,
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('plans', ['id' => $plan->id, 'name' => '3 Hour Ticket', 'price' => '700.00']);
});

test('plan update rejects absurd data limit entered in bytes instead of MB', function () {
    [$team, $user] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create();

    $this->actingAs($user)
        ->patch("/{$team->slug}/plans/{$plan->id}", [
            'name' => $plan->name,
            'price' => 500,
            'data_limit_mb' => 3221225472, // 3 GiB expressed in bytes, typed into the MB field
        ])
        ->assertSessionHasErrors('data_limit_mb');

    $this->actingAs($user)
        ->patch("/{$team->slug}/plans/{$plan->id}", [
            'name' => $plan->name,
            'price' => 500,
            'upload_rate' => 'not-a-rate!!',
        ])
        ->assertSessionHasErrors('upload_rate');
});

test('cashier cannot manage plans but can view them', function () {
    [$team, $owner] = tenantWithUser();
    $cashier = User::factory()->create();
    $team->members()->attach($cashier, ['role' => TeamRole::Cashier->value]);

    $this->actingAs($cashier)->get("/{$team->slug}/plans")->assertOk();

    $this->actingAs($cashier)
        ->post("/{$team->slug}/plans", ['name' => 'Nope', 'price' => 100])
        ->assertForbidden();
});

test('role permissions include fine grained hotspot permissions', function () {
    expect(TeamRole::Cashier->hasPermission(TeamPermission::SalesCreate))->toBeTrue()
        ->and(TeamRole::Cashier->hasPermission(TeamPermission::GatewayManage))->toBeFalse()
        ->and(TeamRole::Viewer->hasPermission(TeamPermission::ReportsExport))->toBeTrue()
        ->and(TeamRole::Admin->hasPermission(TeamPermission::RouterApply))->toBeTrue()
        ->and(TeamRole::Admin->hasPermission(TeamPermission::GatewayManage))->toBeFalse()
        ->and(TeamRole::Owner->hasPermission(TeamPermission::GatewayManage))->toBeTrue();
});
