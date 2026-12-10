<?php

use App\Enums\TeamRole;
use App\Enums\VoucherStatus;
use App\Models\Plan;
use App\Models\PrintJob;
use App\Models\Sale;
use App\Models\User;
use App\Models\Voucher;
use App\Services\VoucherService;
use Inertia\Testing\AssertableInertia as Assert;

test('batch generation creates unique unused vouchers with prefix', function () {
    [$team, $user] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create();

    $batch = app(VoucherService::class)->generateBatch($team, $plan, $user, 20, 'W-', 8, true);

    expect($batch->vouchers()->count())->toBe(20)
        ->and($batch->vouchers()->get()->unique('code')->count())->toBe(20)
        ->and($batch->vouchers()->first()->code)->toStartWith('W-')
        ->and($batch->vouchers()->first()->password)->not->toBeNull()
        ->and($batch->vouchers()->first()->status)->toBe(VoucherStatus::Unused);
});

test('print marks printed_at and count and records a print job', function () {
    [$team, $user] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create();
    $batch = app(VoucherService::class)->generateBatch($team, $plan, $user, 3);
    $ids = $batch->vouchers()->pluck('id')->implode(',');

    $this->actingAs($user)
        ->get("/{$team->slug}/vouchers/print?ids={$ids}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('vouchers/print')
            ->has('vouchers', 3)
            ->where('vouchers.0.isReprint', false)
            ->where('vouchers.0.qrSvg', fn ($svg) => str_contains($svg, '<svg'))
        );

    expect(Voucher::query()->where('team_id', $team->id)->where('print_count', 1)->count())->toBe(3)
        ->and(PrintJob::query()->where('team_id', $team->id)->where('voucher_count', 3)->exists())->toBeTrue();

    // Reprint is flagged.
    $this->actingAs($user)
        ->get("/{$team->slug}/vouchers/print?ids={$ids}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('vouchers.0.isReprint', true));

    expect(Voucher::query()->where('team_id', $team->id)->first()->print_count)->toBe(2);
});

test('extend sets a future expiry and revives an expired voucher', function () {
    [$team, $user] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create();
    $voucher = Voucher::factory()->for($team)->for($plan)->create([
        'status' => VoucherStatus::Expired,
        'expires_at' => now()->subDay(),
    ]);

    $this->actingAs($user)
        ->post("/{$team->slug}/vouchers/{$voucher->id}/extend", ['days' => 7])
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'extended to'));

    expect($voucher->fresh()->expires_at->isFuture())->toBeTrue()
        ->and($voucher->fresh()->status)->toBe(VoucherStatus::Unused);
});

test('delete removes unused and sold vouchers alike, keeping the sale record', function () {
    [$team, $user] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create();
    $unused = Voucher::factory()->for($team)->for($plan)->create(['status' => VoucherStatus::Unused]);
    $sold = Voucher::factory()->for($team)->for($plan)->sold()->create();

    $this->actingAs($user)
        ->delete("/{$team->slug}/vouchers/{$unused->id}")
        ->assertRedirect();
    $this->assertDatabaseMissing('vouchers', ['id' => $unused->id]);

    // Sold vouchers referenced by a sale item can also be deleted; the
    // sale item survives with its voucher link cleared (nullOnDelete).
    $sale = Sale::factory()->for($team)->create();
    $item = $sale->items()->create([
        'team_id' => $team->id, 'plan_id' => $plan->id, 'voucher_id' => $sold->id,
        'qty' => 1, 'unit_price' => $plan->price, 'line_total' => $plan->price,
    ]);

    $this->actingAs($user)
        ->delete("/{$team->slug}/vouchers/{$sold->id}")
        ->assertRedirect()
        ->assertSessionHas('success', 'Voucher deleted.');

    $this->assertDatabaseMissing('vouchers', ['id' => $sold->id]);
    $this->assertDatabaseHas('sales', ['id' => $sale->id]);
    expect($item->fresh()->voucher_id)->toBeNull();

    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'voucher.deleted',
    ]);
});

test('print by id range selects only that range', function () {
    [$team, $user] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create();
    $batch = app(VoucherService::class)->generateBatch($team, $plan, $user, 5);
    $ids = $batch->vouchers()->orderBy('id')->pluck('id')->all();

    $this->actingAs($user)
        ->get("/{$team->slug}/vouchers/print?from={$ids[1]}&to={$ids[3]}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('vouchers/print')
            ->has('vouchers', 3)
        );
});

test('voucher PDF export returns a pdf and marks vouchers printed', function () {
    [$team, $user] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create();
    $voucher = Voucher::factory()->for($team)->for($plan)->create(['code' => 'PDFCODE1']);

    $response = $this->actingAs($user)
        ->get("/{$team->slug}/vouchers/print.pdf?ids={$voucher->id}");

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('application/pdf')
        ->and(substr((string) $response->getContent(), 0, 4))->toBe('%PDF')
        ->and($voucher->fresh()->print_count)->toBe(1);
});

test('viewer cannot print vouchers', function () {
    [$team, $owner] = tenantWithUser();
    $viewer = User::factory()->create();
    $team->members()->attach($viewer, ['role' => TeamRole::Viewer->value]);
    $plan = Plan::factory()->for($team)->create();
    $voucher = Voucher::factory()->for($team)->for($plan)->create();

    $this->actingAs($viewer)
        ->get("/{$team->slug}/vouchers/print?ids={$voucher->id}")
        ->assertForbidden();
});

test('expire command expires due vouchers', function () {
    [$team, $user] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create();
    $voucher = Voucher::factory()->for($team)->for($plan)->create([
        'expires_at' => now()->subHour(),
        'status' => VoucherStatus::Sold,
    ]);

    $this->artisan('vouchers:expire')->assertSuccessful();

    expect($voucher->fresh()->status)->toBe(VoucherStatus::Expired);
});
