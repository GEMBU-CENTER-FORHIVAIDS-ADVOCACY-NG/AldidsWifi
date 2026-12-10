<?php

use App\Enums\TeamPermission;
use App\Enums\TeamRole;
use App\Models\PlatformSetting;
use App\Models\PrintTemplate;
use App\Models\Team;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('owner can customize role permissions and they take effect immediately', function () {
    [$team, $owner] = tenantWithUser();
    $cashier = User::factory()->create();
    $team->members()->attach($cashier, ['role' => TeamRole::Cashier->value]);

    expect($cashier->hasTeamPermission($team, TeamPermission::SalesCreate))->toBeTrue();

    $this->actingAs($owner)
        ->patch("/settings/teams/{$team->slug}/role-permissions", [
            'permissions' => [
                'cashier' => ['vouchers.print'],
            ],
        ])
        ->assertRedirect();

    $cashier->refresh();
    $team->refresh();
    expect($cashier->hasTeamPermission($team, TeamPermission::SalesCreate))->toBeFalse()
        ->and($cashier->hasTeamPermission($team, TeamPermission::VouchersPrint))->toBeTrue()
        ->and($owner->hasTeamPermission($team, TeamPermission::SalesCreate))->toBeTrue();

    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'team.role_permissions_updated',
    ]);

    // The matrix on the team settings page reflects effective permissions.
    $this->actingAs($owner)
        ->get("/settings/teams/{$team->slug}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('permissionMatrix', fn ($matrix) => collect($matrix)->firstWhere('role', 'cashier')['permissions'] === ['vouchers.print'])
            ->where('canEditRolePermissions', true)
        );

    // Non-owners cannot edit, even admins with team:update.
    $admin = User::factory()->create();
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $this->actingAs($admin)
        ->patch("/settings/teams/{$team->slug}/role-permissions", [
            'permissions' => ['cashier' => ['sales.create']],
        ])
        ->assertForbidden();
});

test('platform admin can edit tenant details and soft-delete a tenant', function () {
    [$team, $owner] = tenantWithUser();
    $admin = User::factory()->platformAdmin()->create();

    $this->actingAs($admin)
        ->get("/platform/tenants/{$team->id}/edit")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('platform/tenant-edit')->where('tenant.slug', $team->slug));

    $this->actingAs($admin)
        ->patch("/platform/tenants/{$team->id}/details", [
            'name' => 'Renamed Business',
            'currency' => 'ghs',
            'timezone' => 'Africa/Accra',
            'locale' => 'en',
            'max_staff' => 7,
            'max_vouchers' => null,
        ])
        ->assertRedirect(route('platform.tenants.index'));

    $team->refresh();
    expect($team->name)->toBe('Renamed Business')
        ->and($team->currency)->toBe('GHS')
        ->and($team->timezone)->toBe('Africa/Accra')
        ->and($team->limits['max_staff'])->toBe(7);

    // The admin's own current team cannot be deleted from here.
    $team->members()->attach($admin, ['role' => TeamRole::Owner->value]);
    $admin->switchTeam($team);
    $admin->refresh();
    $this->actingAs($admin)
        ->delete("/platform/tenants/{$team->id}")
        ->assertStatus(422);

    // Use a different current team, then deletion works (soft).
    [$otherTeam, $otherOwner] = tenantWithUser();
    $otherTeam->members()->attach($admin, ['role' => TeamRole::Owner->value]);
    $admin->switchTeam($otherTeam);
    $admin->refresh();
    $this->actingAs($admin)
        ->delete("/platform/tenants/{$team->id}")
        ->assertRedirect(route('platform.tenants.index'));

    expect(Team::find($team->id))->toBeNull()
        ->and(Team::withTrashed()->find($team->id))->not->toBeNull();

    // Former members lose access immediately.
    $this->actingAs($owner)->get("/{$team->slug}/dashboard")->assertForbidden();
});

test('impersonate redirects to the target team dashboard even when the admin active team differs', function () {
    [$adminTeam] = tenantWithUser();
    $admin = User::factory()->platformAdmin()->create();
    $adminTeam->members()->attach($admin, ['role' => TeamRole::Owner->value]);
    $admin->switchTeam($adminTeam);
    $admin->refresh();

    [$team, $owner] = tenantWithUser();

    $this->actingAs($admin)
        ->post("/platform/impersonate/{$owner->id}")
        ->assertRedirect("/{$team->slug}/dashboard");

    // First load must succeed (previously 403 from the admin-team URL).
    $this->get("/{$team->slug}/dashboard")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('currentTeam.slug', $team->slug)
            ->where('impersonation.targetName', $owner->name)
            ->where('impersonation.adminName', $admin->name)
        );

    $this->actingAs($owner)
        ->post('/platform/impersonation/stop')
        ->assertRedirect(route('platform.tenants.index'));
});

test('global platform settings apply to the onboarding wizard', function () {
    $admin = User::factory()->platformAdmin()->create();

    $this->actingAs($admin)
        ->patch('/platform/settings', [
            'default_currency' => 'ghs',
            'default_timezone' => 'Africa/Accra',
            'default_locale' => 'fr',
            'new_tenant_status' => 'active',
            'default_max_staff' => 5,
            'default_max_vouchers' => 1000,
            'default_template_type' => 'thermal_voucher',
        ])
        ->assertRedirect();

    expect(PlatformSetting::get('default_currency'))->toBe('GHS')
        ->and(PlatformSetting::get('default_max_staff'))->toBe(5);

    $this->actingAs($admin)
        ->post('/platform/tenants', [
            'tenant_name' => 'Wizard Business',
            'owner_name' => 'Wiz Owner',
            'owner_email' => 'wiz@example.com',
            'owner_password' => 'password123',
        ])
        ->assertRedirect(route('platform.tenants.index'));

    $team = Team::query()->where('name', 'Wizard Business')->first();
    expect($team)->not->toBeNull()
        ->and($team->status->value)->toBe('active')
        ->and($team->currency)->toBe('GHS')
        ->and($team->timezone)->toBe('Africa/Accra')
        ->and($team->limits['max_staff'])->toBe(5)
        ->and($team->limits['max_vouchers'])->toBe(1000);

    $template = PrintTemplate::query()->where('team_id', $team->id)->where('is_default', true)->first();
    expect($template)->not->toBeNull()
        ->and($template->type->value)->toBe('thermal_voucher');

    // Non-platform users cannot open global settings.
    [$tenant, $owner] = tenantWithUser();
    $this->actingAs($owner)->get('/platform/settings')->assertForbidden();
});
