<?php

use App\Models\Plan;
use App\Support\PortalToken;
use Inertia\Testing\AssertableInertia as Assert;

test('portal landing lists active plans for the tenant', function () {
    [$team] = tenantWithUser();
    Plan::factory()->for($team)->create(['name' => 'Day Pass']);
    Plan::factory()->for($team)->inactive()->create(['name' => 'Old Plan']);

    $this->get("/p/{$team->slug}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('portal/index')
            ->where('tenant.slug', $team->slug)
            ->has('plans', 1)
            ->where('plans.0.name', 'Day Pass')
        );
});

test('portal for suspended tenant shows no plans', function () {
    [$team] = tenantWithUser();
    $team->update(['status' => 'suspended']);
    Plan::factory()->for($team)->create();

    $this->get("/p/{$team->slug}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('tenant.suspended', true)
            ->has('plans', 0)
        );
});

test('portal token roundtrip, tamper and expiry', function () {
    [$team] = tenantWithUser();
    $tokens = app(PortalToken::class);

    $issued = $tokens->issue($team, 'AA:BB:CC:DD:EE:FF', '192.168.88.10', 'http://hotspot.test/login', 'http://example.com/');

    expect($tokens->verify($issued['token'], $team->id))->not->toBeNull()
        ->and($tokens->verify($issued['token'], $team->id + 999))->toBeNull()
        ->and($tokens->verify($issued['token'].'x', $team->id))->toBeNull();

    $this->travel(31)->minutes();
    expect($tokens->verify($issued['token'], $team->id))->toBeNull();
});

test('hotspot login page redirects to the tenant portal with RouterOS variables', function () {
    [$team] = tenantWithUser();
    $router = \App\Models\Router::factory()->for($team)->create();

    $html = app(\App\Services\HotspotLoginPageService::class)
        ->generate($team, $router, 'http://10.100.88.10:8000');

    expect($html)->toContain('http://10.100.88.10:8000/p/'.$team->slug)
        ->and($html)->toContain('$(mac)')
        ->and($html)->toContain('$(link-login)')
        ->and($html)->toContain('$(link-orig)');
});

test('router login page download requires router manage permission', function () {
    [$team, $owner] = tenantWithUser();
    \App\Models\Router::factory()->for($team)->create();

    $this->actingAs($owner)
        ->get("/{$team->slug}/router/login-page?base_url=http://10.100.88.10")
        ->assertOk()
        ->assertHeader('Content-Type', 'text/html; charset=utf-8')
        ->assertHeader('Content-Disposition', 'attachment; filename="login.html"')
        ->assertSee('http://10.100.88.10/p/'.$team->slug, false);

    // Preview serves the same page inline for browser rendering.
    $this->actingAs($owner)
        ->get("/{$team->slug}/router/login-page?preview=1&base_url=http://10.100.88.10")
        ->assertOk()
        ->assertHeader('Content-Disposition', 'inline; filename="login.html"')
        ->assertSee('$(mac)', false);

    $cashier = \App\Models\User::factory()->create();
    $team->members()->attach($cashier, ['role' => \App\Enums\TeamRole::Cashier->value]);

    $this->actingAs($cashier)
        ->get("/{$team->slug}/router/login-page")
        ->assertForbidden();
});

test('ticket status page shows voucher usage and isolates tenants', function () {
    [$team] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create(['name' => '1GB', 'price' => 500, 'data_limit_bytes' => 1073741824]);
    $voucher = \App\Models\Voucher::factory()->for($team)->for($plan)->create([
        'code' => 'STATUS01',
        'status' => \App\Enums\VoucherStatus::Active,
        'data_used_bytes' => 524288,
        'uptime_used_seconds' => 3600,
        'activated_at' => now()->subHour(),
    ]);

    $this->get("/p/{$team->slug}/status?code=STATUS01")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('portal/status')
            ->where('found', true)
            ->where('voucher.code', 'STATUS01')
            ->where('voucher.planName', '1GB')
            ->where('voucher.dataUsedBytes', 524288)
        );

    // Unknown code and another tenant's code both report not found.
    $this->get("/p/{$team->slug}/status?code=NOPE1234")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('found', false));

    [$otherTeam] = tenantWithUser();
    $this->get("/p/{$otherTeam->slug}/status?code=STATUS01")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('found', false));
});

test('fallback hotspot pages contain the RouterOS template variables', function () {
    [$team] = tenantWithUser();

    $pages = app(\App\Services\HotspotFallbackPagesService::class)->pages($team);

    expect(array_keys($pages))->toBe(['login.html', 'status.html', 'logout.html', 'alogin.html', 'error.html'])
        ->and($pages['login.html'])->toContain('action="$(link-login)"')
        ->and($pages['login.html'])->toContain('name="username"')
        ->and($pages['status.html'])->toContain('$(bytes-in-nice)')
        ->and($pages['status.html'])->toContain('$(link-logout)')
        ->and($pages['alogin.html'])->toContain('$(link-orig)')
        ->and($pages['error.html'])->toContain('$(error)');
});

test('fallback pages download as zip and preview inline', function () {
    [$team, $owner] = tenantWithUser();
    \App\Models\Router::factory()->for($team)->create();

    $zip = $this->actingAs($owner)
        ->get("/{$team->slug}/router/fallback-pages")
        ->assertOk()
        ->assertHeader('Content-Type', 'application/zip');

    $tmp = tempnam(sys_get_temp_dir(), 'fallback-test-');
    file_put_contents($tmp, $zip->getContent());
    $archive = new ZipArchive;
    expect($archive->open($tmp))->toBeTrue();
    $names = [];
    for ($i = 0; $i < $archive->numFiles; $i++) {
        $names[] = $archive->getNameIndex($i);
    }
    $archive->close();
    unlink($tmp);

    expect($names)->toContain('login.html', 'status.html', 'logout.html', 'alogin.html', 'error.html');

    $this->actingAs($owner)
        ->get("/{$team->slug}/router/fallback-pages?preview=status.html")
        ->assertOk()
        ->assertHeader('Content-Disposition', 'inline; filename="status.html"')
        ->assertSee('$(bytes-in-nice)', false);

    $cashier = \App\Models\User::factory()->create();
    $team->members()->attach($cashier, ['role' => \App\Enums\TeamRole::Cashier->value]);
    $this->actingAs($cashier)
        ->get("/{$team->slug}/router/fallback-pages")
        ->assertForbidden();
});

test('link-login host must match tenant router', function () {
    $tokens = app(PortalToken::class);

    expect($tokens->linkLoginMatchesTenant('http://hotspot.test/login', 'hotspot.test', '192.168.88.1'))->toBeTrue()
        ->and($tokens->linkLoginMatchesTenant('http://evil.test/login', 'hotspot.test', '192.168.88.1'))->toBeFalse()
        ->and($tokens->linkLoginMatchesTenant('http://192.168.88.1/login', 'hotspot.test', '192.168.88.1'))->toBeTrue();
});
