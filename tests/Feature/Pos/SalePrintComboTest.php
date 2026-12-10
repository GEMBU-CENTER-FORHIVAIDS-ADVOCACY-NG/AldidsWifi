<?php

use App\Enums\TeamRole;
use App\Models\Plan;
use App\Models\PrintTemplate;
use App\Models\Sale;
use App\Models\User;
use App\Services\PosSaleService;
use App\Support\TenantContext;
use Inertia\Testing\AssertableInertia as Assert;

function comboSale(): array
{
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create([
        'name' => 'Combo Plan', 'price' => 1000, 'rate_limit' => '1M/1M',
    ]);

    $result = app(PosSaleService::class)->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 2]], [
        ['method' => 'cash', 'amount' => 2000, 'tendered' => 2500],
    ], customerData: ['name' => 'Combo Buyer', 'phone' => '08034560000']);

    return [$team, $cashier, $plan, $result['sale'], $result['vouchers']];
}

test('combo print shows grouped receipt lines, payments, change and ticket cards, and marks vouchers printed', function () {
    [$team, $cashier, $plan, $sale, $vouchers] = comboSale();

    $this->actingAs($cashier)
        ->get("/{$team->slug}/pos/sales/{$sale->id}/print?format=thermal&change_due=500.00")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('pos/sale-print')
            ->where('format', 'thermal')
            ->where('sale.receiptNo', 'R-000001')
            ->where('sale.total', '2000.00')
            ->where('sale.customerName', 'Combo Buyer')
            ->where('changeDue', '500.00')
            ->has('items', 1)
            ->where('items.0.planName', 'Combo Plan')
            ->where('items.0.qty', 2)
            ->where('items.0.lineTotal', '2000.00')
            ->has('payments', 1)
            ->where('payments.0.methodLabel', 'Cash')
            ->where('payments.0.amount', '2000.00')
            ->has('vouchers', 2)
            ->where('vouchers.0.rateLimit', '1M/1M')
            ->where('vouchers.0.qrSvg', fn ($svg) => str_contains($svg, '<svg'))
        );

    foreach ($vouchers as $voucher) {
        expect($voucher->fresh()->print_count)->toBe(1);
    }

    $this->assertDatabaseHas('print_jobs', [
        'sale_id' => $sale->id,
        'voucher_count' => 2,
        'user_id' => $cashier->id,
    ]);
    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'sale.receipt_printed',
        'subject_id' => $sale->id,
    ]);
});

test('receipt only print does not mark vouchers printed', function () {
    [$team, $cashier, $plan, $sale, $vouchers] = comboSale();

    $this->actingAs($cashier)
        ->get("/{$team->slug}/pos/sales/{$sale->id}/print?include_vouchers=0")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('vouchers', 0)
            ->where('changeDue', null)
        );

    expect($vouchers[0]->fresh()->print_count)->toBe(0);
    $this->assertDatabaseHas('print_jobs', ['sale_id' => $sale->id, 'voucher_count' => 0]);
});

test('combo print honors explicit template selection and rejects unknown templates', function () {
    [$team, $cashier, $plan, $sale, $vouchers] = comboSale();
    $thermal = PrintTemplate::factory()->for($team)->thermal()->create([
        'name' => 'Thermal combo',
        'layout' => ['qr_mode' => 'plain_code', 'per_page' => 1, 'qr_error_correction' => 'H'],
    ]);

    $this->actingAs($cashier)
        ->get("/{$team->slug}/pos/sales/{$sale->id}/print?format=a4&template={$thermal->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('format', 'a4')
            ->where('template.id', $thermal->id)
            ->where('layout.qr_mode', 'plain_code')
            ->where('layout.qr_error_correction', 'H')
            ->has('vouchers', 2)
        );

    $this->assertDatabaseHas('print_jobs', ['sale_id' => $sale->id, 'template_id' => $thermal->id]);

    $this->actingAs($cashier)
        ->get("/{$team->slug}/pos/sales/{$sale->id}/print?template=999999")
        ->assertNotFound();
});

test('pending transfer sale prints a receipt without tickets yet', function () {
    [$team, $cashier] = tenantWithUser();
    $team->update(['settings' => ['transfer_requires_confirmation' => true]]);
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create(['price' => 1000]);

    $result = app(PosSaleService::class)->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'bank_transfer', 'amount' => 1000, 'bank_name' => 'GTBank', 'depositor_name' => 'Ada'],
    ]);
    $sale = $result['sale'];

    $this->actingAs($cashier)
        ->get("/{$team->slug}/pos/sales/{$sale->id}/print")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('sale.status', 'partial')
            ->has('vouchers', 0)
            ->where('payments.0.methodLabel', 'Bank transfer')
            ->where('payments.0.status', 'pending_confirmation')
        );
});

test('viewers cannot print receipts and cross-tenant sales are 404', function () {
    [$team, $cashier, $plan, $sale] = comboSale();

    $viewer = User::factory()->create();
    $team->members()->attach($viewer, ['role' => TeamRole::Viewer->value]);

    $this->actingAs($viewer)
        ->get("/{$team->slug}/pos/sales/{$sale->id}/print")
        ->assertForbidden();

    [$otherTeam] = tenantWithUser();
    $foreign = Sale::factory()->for($otherTeam)->create();

    $this->actingAs($cashier)
        ->get("/{$team->slug}/pos/sales/{$foreign->id}/print")
        ->assertNotFound();
});

test('POS sale flash carries sale and voucher ids for immediate printing, and auto-print setting persists', function () {
    [$team, $cashier] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create(['price' => 500]);

    $this->actingAs($cashier)
        ->post("/{$team->slug}/pos/sales", [
            'items' => [['plan_id' => $plan->id, 'qty' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 500, 'tendered' => 1000]],
            'customer_name' => 'Flash Buyer',
            'customer_phone' => '08039876543',
        ])
        ->assertRedirect();

    expect(session('sale.saleId'))->toBeInt()
        ->and(session('sale.voucherIds'))->toHaveCount(1)
        ->and(session('sale.changeDue'))->toBe('500.00');

    $this->actingAs($cashier)
        ->patch(route('teams.update', ['team' => $team->slug]), [
            'name' => $team->name,
            'pos_auto_print' => 'combo',
        ])
        ->assertRedirect();

    expect($team->fresh()->setting('pos_auto_print'))->toBe('combo');

    $this->actingAs($cashier)
        ->get("/{$team->slug}/pos")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('autoPrint', 'combo'));
});
