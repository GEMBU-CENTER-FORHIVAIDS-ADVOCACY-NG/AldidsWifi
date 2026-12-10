<?php

use App\Enums\TeamRole;
use App\Models\Plan;
use App\Models\Team;
use App\Models\User;
use App\Models\Voucher;
use App\Services\ThermalPrinterService;
use App\Support\PrintTemplateLayout;
use App\Support\TenantContext;
use App\Support\VoucherPrintCards;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Mike42\Escpos\PrintConnectors\PrintConnector;

class LogoCapturingConnector implements PrintConnector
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

function uploadTeamLogo(Team $team, User $user, string $extension = 'png'): void
{
    $file = UploadedFile::fake()->image('logo.'.$extension, 40, 20);

    test()->actingAs($user)
        ->post("/settings/teams/{$team->slug}/logo", ['logo' => $file])
        ->assertRedirect();
}

test('owner can upload a logo, it is served publicly, and removal deletes it', function () {
    Storage::fake('local');
    [$team, $owner] = tenantWithUser();

    uploadTeamLogo($team, $owner);

    $team->refresh();
    expect($team->logo_path)->not->toBeNull()
        ->and($team->logo_path)->toStartWith("tenants/{$team->id}/logo/")
        ->and(Storage::disk('local')->exists($team->logo_path))->toBeTrue();

    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'team.logo_updated',
    ]);

    // Public by slug (portal/print branding), no login needed.
    $this->get("/logos/{$team->slug}")->assertOk();

    $this->actingAs($owner)
        ->delete("/settings/teams/{$team->slug}/logo")
        ->assertRedirect();

    expect($team->fresh()->logo_path)->toBeNull();

    $this->get("/logos/{$team->slug}")->assertNotFound();
});

test('cashiers cannot change the logo and svg uploads are rejected', function () {
    Storage::fake('local');
    [$team, $owner] = tenantWithUser();

    $cashier = User::factory()->create();
    $team->members()->attach($cashier, ['role' => TeamRole::Cashier->value]);

    $this->actingAs($cashier)
        ->post("/settings/teams/{$team->slug}/logo", [
            'logo' => UploadedFile::fake()->image('logo.png'),
        ])
        ->assertForbidden();

    $this->actingAs($owner)
        ->post("/settings/teams/{$team->slug}/logo", [
            'logo' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml'),
        ])
        ->assertSessionHasErrors('logo');
});

test('voucher print and PDF data carry the tenant logo', function () {
    Storage::fake('local');
    [$team, $owner] = tenantWithUser();
    uploadTeamLogo($team, $owner);
    $team->refresh();

    $plan = Plan::factory()->for($team)->create();
    $voucher = Voucher::factory()->for($team)->for($plan)->create(['code' => 'LOGO0001']);

    $this->actingAs($owner)
        ->get("/{$team->slug}/vouchers/print?ids={$voucher->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('tenant.logoUrl', fn ($url) => str_contains((string) $url, '/logos/'.$team->slug))
            ->where('layout.show_logo', true)
        );

    $dataUri = app(VoucherPrintCards::class)->logoDataUri($team);
    expect($dataUri)->toStartWith('data:image/png;base64,');

    $pdfData = app(VoucherPrintCards::class)->pdfViewData(
        $team,
        PrintTemplateLayout::normalize([]),
        new Collection([$voucher]),
        'http://hotspot.test',
        'SSID',
        'http://portal.test',
    );
    expect($pdfData['tenant']['logoDataUri'])->toStartWith('data:image/png;base64,');
});

test('escpos prints the png logo as raster unless show_logo is off', function () {
    Storage::fake('local');
    [$team, $owner] = tenantWithUser();
    $team->update([
        'settings' => array_merge($team->settings ?? [], [
            'escpos_printer' => ['enabled' => true, 'host' => '192.0.2.10', 'port' => 9100, 'paper' => 80],
        ]),
    ]);
    app(TenantContext::class)->set($team);
    uploadTeamLogo($team, $owner);
    $team->refresh();

    $plan = Plan::factory()->for($team)->create();
    $voucher = Voucher::factory()->for($team)->for($plan)->create(['code' => 'LOGOESC1']);
    $service = app(ThermalPrinterService::class);

    $connector = new LogoCapturingConnector;
    $result = $service->printVouchers(
        $team,
        new Collection([$voucher]),
        PrintTemplateLayout::normalize([]),
        'http://hotspot.test',
        'SSID',
        'http://portal.test',
        $connector,
    );
    expect($result['ok'])->toBeTrue()
        ->and(str_contains($connector->buffer, "\x1dv"))->toBeTrue();

    $connector2 = new LogoCapturingConnector;
    $result2 = $service->printVouchers(
        $team,
        new Collection([$voucher]),
        PrintTemplateLayout::normalize(['show_logo' => false]),
        'http://hotspot.test',
        'SSID',
        'http://portal.test',
        $connector2,
    );
    expect($result2['ok'])->toBeTrue()
        ->and(str_contains($connector2->buffer, "\x1dv"))->toBeFalse()
        ->and($connector2->buffer)->toContain('LOGOESC1');
});
