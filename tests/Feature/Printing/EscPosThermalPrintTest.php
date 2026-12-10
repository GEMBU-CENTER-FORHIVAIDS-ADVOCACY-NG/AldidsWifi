<?php

use App\Models\Plan;
use App\Models\Sale;
use App\Models\Team;
use App\Models\Voucher;
use App\Services\PosSaleService;
use App\Services\ThermalPrinterService;
use App\Support\PrintTemplateLayout;
use App\Support\QrPayloadBuilder;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Inertia\Testing\AssertableInertia as Assert;
use Mike42\Escpos\PrintConnectors\PrintConnector;

class CapturingEscPosConnector implements PrintConnector
{
    public string $buffer = '';

    public function __destruct() {}

    public function finalize(): void {}

    public function read(int $len): bool|string
    {
        return '';
    }

    public function write(string $data): void
    {
        $this->buffer .= $data;
    }
}

class FakeThermalPrinterService extends ThermalPrinterService
{
    public bool $failNext = false;

    public int $voucherCalls = 0;

    public int $receiptCalls = 0;

    public int $testCalls = 0;

    public function printVouchers(Team $team, Collection $vouchers, array $layout, string $hotspotBase, string $ssid, string $portalUrl, ?PrintConnector $connector = null): array
    {
        $this->voucherCalls++;

        return $this->failNext
            ? ['ok' => false, 'error' => 'Connection refused (fake)']
            : ['ok' => true, 'error' => null];
    }

    public function printSaleReceipt(Team $team, Sale $sale, array $layout, string $hotspotBase, string $ssid, string $portalUrl, bool $includeVouchers = true, ?string $changeDue = null, ?PrintConnector $connector = null): array
    {
        $this->receiptCalls++;

        return $this->failNext
            ? ['ok' => false, 'error' => 'Connection refused (fake)']
            : ['ok' => true, 'error' => null];
    }

    public function printTest(Team $team, ?PrintConnector $connector = null): array
    {
        $this->testCalls++;

        return $this->failNext
            ? ['ok' => false, 'error' => 'Connection refused (fake)']
            : ['ok' => true, 'error' => null];
    }
}

function thermalTeam(): array
{
    [$team, $owner] = tenantWithUser();
    $team->update([
        'name' => 'Thermal Shop',
        'settings' => array_merge($team->settings ?? [], [
            'escpos_printer' => ['enabled' => true, 'host' => '192.0.2.10', 'port' => 9100, 'paper' => 80],
            'ssid' => 'ShopWiFi',
            'support_phone' => '08030000000',
        ]),
    ]);
    app(TenantContext::class)->set($team);

    return [$team, $owner];
}

test('escpos voucher print emits tenant, code, pin, ssid and QR commands to the connector', function () {
    [$team] = thermalTeam();
    $plan = Plan::factory()->for($team)->create(['name' => '1GB Deal', 'price' => 500, 'rate_limit' => '1M/1M']);
    $voucher = Voucher::factory()->for($team)->for($plan)->create([
        'code' => 'ESCPOS001', 'password' => '9876', 'expires_at' => now()->addDays(5),
    ]);

    $layout = PrintTemplateLayout::normalize([
        'qr_mode' => 'auto_login', 'show_ssid' => true, 'show_serial' => true,
        'show_rate_limit' => true, 'show_expiry' => true,
    ]);

    $connector = new CapturingEscPosConnector;
    $result = app(ThermalPrinterService::class)->printVouchers(
        $team,
        new Collection([$voucher]),
        $layout,
        'http://hotspot.test',
        'ShopWiFi',
        'http://portal.test',
        $connector,
    );

    expect($result['ok'])->toBeTrue()
        ->and($connector->buffer)->toContain('Thermal Shop')
        ->and($connector->buffer)->toContain('ESCPOS001')
        ->and($connector->buffer)->toContain('PIN: 9876')
        ->and($connector->buffer)->toContain('Wi-Fi: ShopWiFi')
        ->and($connector->buffer)->toContain('Serial #'.$voucher->id)
        ->and(str_contains($connector->buffer, "\x1d(k"))->toBeTrue()
        ->and(str_contains($connector->buffer, "\x1dV"))->toBeTrue();
});

test('escpos receipt print includes totals, payment, change and ticket code', function () {
    [$team, $cashier] = thermalTeam();
    $plan = Plan::factory()->for($team)->create(['price' => 1000]);
    $result = app(PosSaleService::class)->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 1000, 'tendered' => 1500],
    ]);
    $sale = $result['sale'];
    $sale->load(['items.plan', 'items.voucher.plan', 'payments', 'customer', 'cashier']);

    $connector = new CapturingEscPosConnector;
    $printed = app(ThermalPrinterService::class)->printSaleReceipt(
        $team,
        $sale,
        PrintTemplateLayout::normalize([]),
        'http://hotspot.test',
        'ShopWiFi',
        'http://portal.test',
        true,
        '500.00',
        $connector,
    );

    expect($printed['ok'])->toBeTrue()
        ->and($connector->buffer)->toContain('R-000001')
        ->and($connector->buffer)->toContain('TOTAL')
        ->and($connector->buffer)->toContain('Change due')
        ->and($connector->buffer)->toContain('Cash')
        ->and($connector->buffer)->toContain($result['vouchers'][0]->code);
});

test('escpos service refuses when no printer is configured', function () {
    [$team] = tenantWithUser();

    $result = app(ThermalPrinterService::class)->printTest($team);

    expect($result['ok'])->toBeFalse()
        ->and($result['error'])->toContain('No thermal printer is configured');
});

test('thermal print endpoint sends and only then marks vouchers printed', function () {
    [$team, $owner] = thermalTeam();
    $plan = Plan::factory()->for($team)->create();
    $voucher = Voucher::factory()->for($team)->for($plan)->create(['code' => 'THERMAL01']);

    $fake = new FakeThermalPrinterService(app(QrPayloadBuilder::class));
    $this->app->instance(ThermalPrinterService::class, $fake);

    $this->actingAs($owner)
        ->post("/{$team->slug}/vouchers/escpos-print", ['ids' => $voucher->id])
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'thermal printer'));

    expect($fake->voucherCalls)->toBe(1)
        ->and($voucher->fresh()->print_count)->toBe(1);

    // Failure path: visible error, no print marking.
    $fake->failNext = true;
    $voucher2 = Voucher::factory()->for($team)->for($plan)->create(['code' => 'THERMAL02']);

    $this->actingAs($owner)
        ->post("/{$team->slug}/vouchers/escpos-print", ['ids' => $voucher2->id])
        ->assertRedirect()
        ->assertSessionHasErrors('escpos');

    expect($voucher2->fresh()->print_count)->toBe(0);
});

test('sale thermal print endpoint marks sale vouchers and records a print job', function () {
    [$team, $cashier] = thermalTeam();
    $plan = Plan::factory()->for($team)->create(['price' => 500]);
    $result = app(PosSaleService::class)->create($team, $cashier, [['plan_id' => $plan->id, 'qty' => 1]], [
        ['method' => 'cash', 'amount' => 500],
    ]);
    $sale = $result['sale'];
    $voucher = $result['vouchers'][0];

    $fake = new FakeThermalPrinterService(app(QrPayloadBuilder::class));
    $this->app->instance(ThermalPrinterService::class, $fake);

    $this->actingAs($cashier)
        ->post("/{$team->slug}/pos/sales/{$sale->id}/escpos-print", ['change_due' => '0.00'])
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'thermal printer'));

    expect($fake->receiptCalls)->toBe(1)
        ->and($voucher->fresh()->print_count)->toBe(1);

    $this->assertDatabaseHas('print_jobs', [
        'team_id' => $team->id,
        'sale_id' => $sale->id,
        'voucher_count' => 1,
    ]);
    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'sale.receipt_printed',
        'subject_id' => $sale->id,
    ]);
});

test('printer settings persist and test print reports visibility', function () {
    [$team, $owner] = tenantWithUser();

    // No printer configured: test print fails visibly.
    $this->actingAs($owner)
        ->post("/{$team->slug}/print-templates/printer/test")
        ->assertRedirect()
        ->assertSessionHasErrors('printer');

    $this->actingAs($owner)
        ->post("/{$team->slug}/print-templates/printer", [
            'enabled' => true, 'host' => '192.0.2.10', 'port' => 9100, 'paper' => 58,
        ])
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'saved'));

    $config = app(ThermalPrinterService::class)->config($team->fresh());
    expect($config)->toBe(['host' => '192.0.2.10', 'port' => 9100, 'paper' => 58, 'enabled' => true]);

    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'printer.updated',
    ]);

    $fake = new FakeThermalPrinterService(app(QrPayloadBuilder::class));
    $this->app->instance(ThermalPrinterService::class, $fake);

    $this->actingAs($owner)
        ->post("/{$team->slug}/print-templates/printer/test")
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Test print sent'));

    expect($fake->testCalls)->toBe(1);

    // Vouchers page exposes the enabled flag for the Thermal print button.
    $this->actingAs($owner)
        ->get("/{$team->slug}/vouchers")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('escposEnabled', true));
});
