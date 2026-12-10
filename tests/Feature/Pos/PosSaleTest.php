<?php

use App\Enums\PaymentStatus;
use App\Enums\SaleStatus;
use App\Enums\VoucherStatus;
use App\Models\CashShift;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Voucher;
use App\Services\PosSaleService;
use App\Support\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

function posPlan($team, float $price = 1000): Plan
{
    return Plan::factory()->for($team)->create(['price' => $price]);
}

test('cash sale computes change and assigns sequential receipt numbers', function () {
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = posPlan($team);
    $service = app(PosSaleService::class);

    $first = $service->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 1000, 'tendered' => 1500],
    ]);

    expect($first['sale']->receipt_no)->toBe('R-000001')
        ->and($first['change_due'])->toBe(500.0)
        ->and($first['sale']->status)->toBe(SaleStatus::Paid)
        ->and($first['vouchers'])->toHaveCount(1)
        ->and($first['vouchers'][0]->status)->toBe(VoucherStatus::Sold);

    $second = $service->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 2]], [
        ['method' => 'cash', 'amount' => 2000],
    ]);

    expect($second['sale']->receipt_no)->toBe('R-000002')
        ->and($second['vouchers'])->toHaveCount(2);
});

test('buying quantity N of a userman plan creates N userman-source vouchers', function () {
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = posPlan($team, 500);
    $plan->update(['source' => 'userman', 'router_profile_name' => '1GB']);

    $result = app(PosSaleService::class)->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 3]], [
        ['method' => 'cash', 'amount' => 1500, 'tendered' => 1500],
    ]);

    expect($result['vouchers'])->toHaveCount(3)
        ->and(collect($result['vouchers'])->pluck('source')->unique()->all())->toBe(['userman'])
        ->and($result['sale']->items)->toHaveCount(3);
});

test('receipt numbers are independent per tenant', function () {
    [$teamA, $cashierA] = tenantWithUser();
    [$teamB, $cashierB] = tenantWithUser();
    $service = app(PosSaleService::class);

    app(TenantContext::class)->set($teamA);
    $planA = posPlan($teamA);
    $a = $service->create($teamA, $cashierA, [['plan_id' => $planA->id, 'qty' => 1]], [['method' => 'cash', 'amount' => 1000]]);

    app(TenantContext::class)->set($teamB);
    $planB = posPlan($teamB);
    $b = $service->create($teamB, $cashierB, [['plan_id' => $planB->id, 'qty' => 1]], [['method' => 'cash', 'amount' => 1000]]);

    expect($a['sale']->receipt_no)->toBe('R-000001')
        ->and($b['sale']->receipt_no)->toBe('R-000001');
});

test('split payment across cash and transfer must equal total', function () {
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = posPlan($team, 1000);

    $result = app(PosSaleService::class)->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 400],
        ['method' => 'bank_transfer', 'amount' => 600, 'bank_name' => 'GTBank', 'depositor_name' => 'Ada'],
    ]);

    expect($result['sale']->status)->toBe(SaleStatus::Paid)
        ->and($result['sale']->payments)->toHaveCount(2);
});

test('mismatched payment total is rejected', function () {
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = posPlan($team, 1000);

    app(PosSaleService::class)->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 900],
    ]);
})->throws(ValidationException::class);

test('pending transfer holds vouchers until confirmed', function () {
    [$team, $cashier] = tenantWithUser();
    $team->update(['settings' => ['transfer_requires_confirmation' => true]]);
    app(TenantContext::class)->set($team);
    $plan = posPlan($team, 1000);
    $service = app(PosSaleService::class);

    $result = $service->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'bank_transfer', 'amount' => 1000, 'bank_name' => 'GTBank', 'depositor_name' => 'Ada'],
    ]);

    expect($result['vouchers'])->toBeEmpty()
        ->and($result['sale']->status)->toBe(SaleStatus::Partial);

    $payment = $result['sale']->payments->first();
    expect($payment->status)->toBe(PaymentStatus::PendingConfirmation);

    $sale = $service->confirmPayment($payment, $cashier);

    expect($sale->status)->toBe(SaleStatus::Paid)
        ->and(Voucher::query()->where('team_id', $team->id)->where('status', VoucherStatus::Sold->value)->count())->toBe(1);
});

test('rejecting a pending transfer fails the sale', function () {
    [$team, $cashier] = tenantWithUser();
    $team->update(['settings' => ['transfer_requires_confirmation' => true]]);
    app(TenantContext::class)->set($team);
    $plan = posPlan($team, 1000);
    $service = app(PosSaleService::class);

    $result = $service->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'bank_transfer', 'amount' => 1000],
    ]);

    $sale = $service->rejectPayment($result['sale']->payments->first(), $cashier, 'No alert received');

    expect($sale->status)->toBe(SaleStatus::Failed);
});

test('voiding a sale reverses payments and disables vouchers', function () {
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = posPlan($team, 1000);
    $service = app(PosSaleService::class);

    $result = $service->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 1000],
    ]);

    $sale = $service->voidSale($result['sale'], $cashier, 'Customer changed mind');

    expect($sale->status)->toBe(SaleStatus::Void)
        ->and($sale->payments->first()->status)->toBe(PaymentStatus::Reversed)
        ->and($result['vouchers'][0]->fresh()->status)->toBe(VoucherStatus::Disabled);
});

test('shift close computes expected cash and variance', function () {
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = posPlan($team, 1000);
    $service = app(PosSaleService::class);

    $shift = CashShift::create([
        'team_id' => $team->id,
        'cashier_id' => $cashier->id,
        'opened_at' => now(),
        'opening_float' => 500,
    ]);

    $service->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 1000],
    ], shift: $shift);

    $shift->movements()->create([
        'team_id' => $team->id,
        'type' => 'payout',
        'amount' => 200,
        'reason' => 'Transport',
        'created_by' => $cashier->id,
    ]);

    $shift->close(1250);

    expect($shift->expected_cash)->toBe('1300.00')
        ->and($shift->variance)->toBe('-50.00');
});

test('transfer proof upload is stored per tenant and attached to the payment', function () {
    Storage::fake('local');
    [$team, $cashier] = tenantWithUser();
    $plan = posPlan($team, 800);

    $this->actingAs($cashier)
        ->post("/{$team->slug}/pos/sales", [
            'items' => [['plan_id' => $plan->id, 'qty' => 1]],
            'payments' => [['method' => 'bank_transfer', 'amount' => 800, 'bank_name' => 'GTBank', 'depositor_name' => 'Ada']],
            'proof_file' => UploadedFile::fake()->image('proof.jpg'),
        ])
        ->assertRedirect();

    $payment = Payment::query()->where('team_id', $team->id)->first();
    expect($payment->proof_path)->not->toBeNull()
        ->and(str_contains((string) $payment->proof_path, "tenants/{$team->id}/proofs/"))->toBeTrue();
    Storage::disk('local')->assertExists($payment->proof_path);

    // The receiving cashier can view the proof; it is tenant-scoped.
    $this->actingAs($cashier)
        ->get("/{$team->slug}/pos/proofs/{$payment->id}")
        ->assertOk();
});

test('quick re-sell lookup returns the last purchased plan for a phone', function () {
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = posPlan($team, 700);

    app(PosSaleService::class)->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 2]], [
        ['method' => 'cash', 'amount' => 1400],
    ], customerData: ['name' => 'Adaeze', 'phone' => '08030000000']);

    $this->actingAs($cashier)
        ->getJson("/{$team->slug}/pos/customers/lookup?phone=08030000000")
        ->assertOk()
        ->assertJson(['found' => true, 'name' => 'Adaeze', 'planId' => $plan->id, 'qty' => 2]);

    $this->actingAs($cashier)
        ->getJson("/{$team->slug}/pos/customers/lookup?phone=9999999")
        ->assertOk()
        ->assertJson(['found' => false]);
});

test('shift Z-report renders shift totals', function () {
    [$team, $cashier] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = posPlan($team, 1000);
    $service = app(PosSaleService::class);

    $shift = CashShift::create([
        'team_id' => $team->id, 'cashier_id' => $cashier->id,
        'opened_at' => now(), 'opening_float' => 500,
    ]);
    $service->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 1000],
    ], shift: $shift);

    $this->actingAs($cashier)
        ->get("/{$team->slug}/pos/shifts/{$shift->id}/report")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pos/shift-report')
            ->where('summary.gross', '1000.00')
            ->where('summary.salesCount', 1)
            ->where('shift.expectedCash', '1500.00')
        );
});

test('pos http sale creates ledger rows', function () {
    [$team, $cashier] = tenantWithUser();
    $plan = posPlan($team, 800);

    $this->actingAs($cashier)
        ->post("/{$team->slug}/pos/sales", [
            'items' => [['plan_id' => $plan->id, 'qty' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 800, 'tendered' => 1000]],
            'customer_phone' => '08030000000',
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('sales', [
        'team_id' => $team->id,
        'channel' => 'pos',
        'status' => 'paid',
        'total' => '800.00',
    ]);
    $this->assertDatabaseHas('customers', ['team_id' => $team->id, 'phone' => '08030000000']);
});
