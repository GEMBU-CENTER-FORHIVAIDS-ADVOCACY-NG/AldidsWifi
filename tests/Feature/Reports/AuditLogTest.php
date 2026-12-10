<?php

use App\Enums\TeamRole;
use App\Models\ActivityLog;
use App\Models\Sale;
use App\Models\User;
use App\Models\Voucher;
use Inertia\Testing\AssertableInertia as Assert;

function auditLogEntry($team, $user, string $action, $subject = null, ?array $meta = null, ?string $createdAt = null): ActivityLog
{
    $log = ActivityLog::create([
        'team_id' => $team->id,
        'user_id' => $user?->id,
        'action' => $action,
        'subject_type' => $subject?->getMorphClass(),
        'subject_id' => $subject?->getKey(),
        'meta' => $meta,
        'ip' => '192.168.88.9',
    ]);

    if ($createdAt) {
        $log->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->saveQuietly();
    }

    return $log;
}

test('audit log lists entries newest first with resolved subject labels', function () {
    [$team, $owner] = tenantWithUser();
    $voucher = Voucher::factory()->for($team)->create(['code' => 'AUDIT001']);
    $sale = Sale::factory()->for($team)->create(['receipt_no' => 'R-000123']);

    auditLogEntry($team, $owner, 'voucher.printed', $voucher, ['count' => 3], now()->subHour()->toDateTimeString());
    auditLogEntry($team, $owner, 'sale.voided', $sale, ['reason' => 'double charge']);

    $this->actingAs($owner)
        ->get("/{$team->slug}/audit-log")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('audit-log/index')
            ->has('logs.data', 2)
            ->where('logs.data.0.action', 'sale.voided')
            ->where('logs.data.0.subject', 'Sale R-000123')
            ->where('logs.data.0.user', $owner->name)
            ->where('logs.data.0.meta.reason', 'double charge')
            ->where('logs.data.1.subject', 'Voucher AUDIT001')
            ->where('logs.total', 2)
        );
});

test('audit log filters by action, user, search text and date range and hides other tenants', function () {
    [$team, $owner] = tenantWithUser();
    $other = User::factory()->create();
    $team->members()->attach($other, ['role' => TeamRole::Admin->value]);

    auditLogEntry($team, $owner, 'sale.created', null, null, now()->subDays(10)->toDateTimeString());
    auditLogEntry($team, $other, 'sale.voided', null, ['reason' => 'mistake'], now()->subDay()->toDateTimeString());
    auditLogEntry($team, $owner, 'router.config.applied', null, null, now()->subDay()->toDateTimeString());

    [$otherTeam, $otherOwner] = tenantWithUser();
    auditLogEntry($otherTeam, $otherOwner, 'sale.voided', null, ['reason' => 'foreign']);

    // Action filter
    $this->actingAs($owner)
        ->get("/{$team->slug}/audit-log?action=sale.voided")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('logs.data', 1)->where('logs.data.0.action', 'sale.voided'));

    // User filter
    $this->actingAs($owner)
        ->get("/{$team->slug}/audit-log?user_id={$other->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('logs.data', 1)->where('logs.data.0.user', $other->name));

    // Search by action fragment and by user name
    $this->actingAs($owner)
        ->get("/{$team->slug}/audit-log?q=router")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('logs.data', 1)->where('logs.data.0.action', 'router.config.applied'));

    $this->actingAs($owner)
        ->get("/{$team->slug}/audit-log?q=".urlencode($other->name))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('logs.data', 1));

    // Date range excludes the 10-day-old entry
    $this->actingAs($owner)
        ->get("/{$team->slug}/audit-log?from=".now()->subDays(2)->toDateString().'&to='.now()->toDateString())
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('logs.data', 2));

    // Invalid range is a validation error, not a 500
    $this->actingAs($owner)
        ->get("/{$team->slug}/audit-log?from=".now()->toDateString().'&to='.now()->subDay()->toDateString())
        ->assertSessionHasErrors('to');
});

test('viewers can read the audit log, cashiers and resellers cannot; CSV export needs reports.export', function () {
    [$team, $owner] = tenantWithUser();
    auditLogEntry($team, $owner, 'sale.created');

    $viewer = User::factory()->create();
    $team->members()->attach($viewer, ['role' => TeamRole::Viewer->value]);
    $cashier = User::factory()->create();
    $team->members()->attach($cashier, ['role' => TeamRole::Cashier->value]);
    $reseller = User::factory()->create();
    $team->members()->attach($reseller, ['role' => TeamRole::Reseller->value]);

    $this->actingAs($viewer)->get("/{$team->slug}/audit-log")->assertOk();
    $this->actingAs($cashier)->get("/{$team->slug}/audit-log")->assertForbidden();
    $this->actingAs($reseller)->get("/{$team->slug}/audit-log")->assertForbidden();

    // Viewers hold reports.export too (same as report exports)…
    $this->actingAs($viewer)->get("/{$team->slug}/audit-log/export")->assertOk();

    // …but cashiers cannot export.
    $this->actingAs($cashier)->get("/{$team->slug}/audit-log/export")->assertForbidden();

    // Owner can export; CSV contains header + the entry.
    $response = $this->actingAs($owner)->get("/{$team->slug}/audit-log/export?action=sale.created");
    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('text/csv')
        ->and($response->streamedContent())
        ->toContain('When,Action,User,Subject,IP')
        ->toContain('sale.created');
});
