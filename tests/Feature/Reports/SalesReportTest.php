<?php

use App\Enums\TeamRole;
use App\Models\Expense;
use App\Models\Plan;
use App\Models\User;
use App\Models\Voucher;
use App\Services\PosSaleService;
use App\Services\SalesReportService;
use App\Support\TenantContext;
use Inertia\Testing\AssertableInertia;

test('report totals reconcile across summary method plan and cashier views', function () {
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create(['price' => 1000]);
    $service = app(PosSaleService::class);

    $service->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 600],
        ['method' => 'bank_transfer', 'amount' => 400],
    ]);
    $service->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 2]], [
        ['method' => 'cash', 'amount' => 2000],
    ]);

    $reports = app(SalesReportService::class);
    $summary = $reports->summary($team, now(), now());
    $byMethod = $reports->byMethod($team, now(), now());
    $byPlan = $reports->byPlan($team, now(), now());
    $byCashier = $reports->byCashier($team, now(), now());

    expect($summary['gross'])->toBe('3000.00')
        ->and($summary['count'])->toBe(2)
        ->and(collect($byMethod)->sum(fn ($r) => (float) $r['amount']))->toBe((float) $summary['gross'])
        ->and(collect($byPlan)->sum(fn ($r) => (float) $r['revenue']))->toBe((float) $summary['gross'])
        ->and(collect($byCashier)->sum(fn ($r) => (float) $r['total']))->toBe((float) $summary['gross'])
        ->and(collect($byPlan)->first()['qty'])->toBe(3);
});

test('reports page and csv export work for accountant role', function () {
    [$team, $owner] = tenantWithUser();
    $accountant = User::factory()->create();
    $team->members()->attach($accountant, ['role' => TeamRole::Viewer->value]);
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create(['price' => 500, 'name' => 'Export Plan']);

    app(PosSaleService::class)->create($team, $owner, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 500],
    ]);

    $this->actingAs($accountant)
        ->get("/{$team->slug}/reports")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('reports/index')
            ->where('summary.gross', '500.00')
        );

    $response = $this->actingAs($accountant)->get("/{$team->slug}/reports/export");
    $response->assertOk();
    expect($response->streamedContent())->toContain('Export Plan');
});

test('each report exports to csv pdf and print', function () {
    [$team, $owner] = tenantWithUser();
    $accountant = User::factory()->create();
    $team->members()->attach($accountant, ['role' => TeamRole::Viewer->value]);
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create(['price' => 500, 'name' => 'Export Plan']);

    app(PosSaleService::class)->create($team, $owner, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 500],
    ]);

    foreach (['summary', 'by-method', 'by-plan', 'by-cashier', 'voucher-inventory', 'sales'] as $report) {
        $csv = $this->actingAs($accountant)->get("/{$team->slug}/reports/{$report}/export?format=csv");
        $csv->assertOk();
        expect($csv->headers->get('Content-Type'))->toContain('text/csv');

        $pdf = $this->actingAs($accountant)->get("/{$team->slug}/reports/{$report}/export?format=pdf");
        $pdf->assertOk();
        expect($pdf->headers->get('Content-Type'))->toContain('application/pdf');
        expect(substr((string) $pdf->getContent(), 0, 4))->toBe('%PDF');
    }

    $disposition = $this->actingAs($accountant)
        ->get("/{$team->slug}/reports/by-method/export?format=csv")
        ->assertOk()
        ->headers->get('Content-Disposition');

    expect($disposition)->toContain('by-method-');
});

test('report print view renders rows and requires reports permission', function () {
    [$team, $owner] = tenantWithUser();
    $cashier = User::factory()->create();
    $team->members()->attach($cashier, ['role' => TeamRole::Cashier->value]);
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create(['price' => 500]);

    app(PosSaleService::class)->create($team, $owner, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 500],
    ]);

    $this->actingAs($owner)
        ->get("/{$team->slug}/reports/by-plan/print")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('reports/print')
            ->where('title', 'Sales by plan')
            ->has('rows', 1)
        );

    $this->actingAs($cashier)
        ->get("/{$team->slug}/reports/by-plan/print")
        ->assertForbidden();

    $this->actingAs($cashier)
        ->get("/{$team->slug}/reports/by-plan/export?format=csv")
        ->assertForbidden();
});

test('extended reports: voided customers usage tax profit and audit', function () {
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create(['price' => 1000]);
    $service = app(PosSaleService::class);
    $reports = app(SalesReportService::class);

    $sale = $service->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 1000],
    ], customerData: ['name' => 'Top Spender', 'phone' => '08011112222'])['sale'];

    $service->voidSale($sale, $cashier, 'Duplicate charge');

    $voided = $reports->voidedSales($team, now(), now());
    expect($voided)->toHaveCount(1)
        ->and($voided[0]['reason'])->toBe('Duplicate charge')
        ->and($voided[0]['voided_by'])->toBe($cashier->name);

    $customers = $reports->topCustomers($team, now(), now());
    // Voided sale no longer counts as paid spend.
    expect($customers)->toBeEmpty();

    $service->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 1000],
    ], customerData: ['name' => 'Top Spender', 'phone' => '08011112222']);
    $customers = $reports->topCustomers($team, now(), now());
    expect($customers[0]['spent'])->toBe('1000.00');

    Expense::create([
        'team_id' => $team->id, 'category' => 'Data', 'amount' => 300,
        'date' => today(), 'created_by' => $cashier->id,
    ]);
    $profit = $reports->profit($team, now(), now());
    $profitRow = collect($profit['rows'])->firstWhere('item', 'Profit');
    expect($profitRow['amount'])->toBe('700.00')
        ->and($profit['expenses_by_category'][0]['category'])->toBe('Data');

    $tax = $reports->taxByMonth($team, now(), now());
    expect($tax[0]['gross'])->toBe('1000.00');

    $voucher = Voucher::query()->where('team_id', $team->id)->first();
    $voucher->update(['data_used_bytes' => 5242880, 'uptime_used_seconds' => 7200]);
    $usage = $reports->usageTop($team);
    expect($usage[0]['code'])->toBe($voucher->code)
        ->and($usage[0]['data_used'])->toContain('MB');

    $audit = $reports->auditRecent($team, now(), now());
    expect(collect($audit)->pluck('action'))->toContain('sale.voided');
});

test('voided report exports to csv', function () {
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create(['price' => 500]);

    $sale = app(PosSaleService::class)->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 500],
    ])['sale'];
    app(PosSaleService::class)->voidSale($sale, $cashier, 'Mistake');

    $cashierOnly = User::factory()->create();
    $team->members()->attach($cashierOnly, ['role' => TeamRole::Cashier->value]);

    $this->actingAs($cashierOnly)
        ->get("/{$team->slug}/reports/voided/export?format=csv")
        ->assertForbidden();

    $csv = $this->actingAs($team->owner())
        ->get("/{$team->slug}/reports/voided/export?format=csv")
        ->assertOk();

    expect($csv->streamedContent())->toContain('Mistake');
});

test('daily summary rebuild aggregates confirmed payments', function () {
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create(['price' => 700]);

    app(PosSaleService::class)->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'pos_terminal', 'amount' => 700],
    ]);

    $this->artisan('reports:aggregate')->assertSuccessful();

    $this->assertDatabaseHas('daily_sales_summaries', [
        'team_id' => $team->id,
        'channel' => 'pos',
        'method' => 'pos_terminal',
        'net' => '700.00',
    ]);
});
