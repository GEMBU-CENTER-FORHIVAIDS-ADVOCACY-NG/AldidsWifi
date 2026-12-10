<?php

use App\Enums\TeamRole;
use App\Models\Plan;
use App\Models\PrintTemplate;
use App\Models\User;
use App\Models\Voucher;
use Inertia\Testing\AssertableInertia as Assert;

function printTemplatePayload(array $layoutOverrides = [], array $overrides = []): array
{
    return array_merge([
        'name' => 'Shop A4 cards',
        'type' => 'a4_grid',
        'is_default' => false,
        'layout' => array_merge([
            'qr_mode' => 'auto_login',
            'per_page' => 12,
            'qr_size' => 'medium',
            'qr_error_correction' => 'M',
            'qr_placement' => 'top',
            'font_family' => 'sans',
            'footer_text' => '',
            'accent_color' => '',
            'cut_lines' => true,
            'show_tenant_name' => true,
            'show_plan_name' => true,
            'show_price' => true,
            'show_duration' => true,
            'show_data_limit' => true,
            'show_validity' => true,
            'show_rate_limit' => false,
            'show_code' => true,
            'show_password' => true,
            'show_qr' => true,
            'show_ssid' => false,
            'show_support_phone' => true,
            'show_serial' => false,
            'show_expiry' => false,
        ], $layoutOverrides),
    ], $overrides);
}

test('first template becomes default automatically and set-default switches it', function () {
    [$team, $owner] = tenantWithUser();

    $this->actingAs($owner)
        ->get("/{$team->slug}/print-templates")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('print-templates/index')
            ->has('templates', 0)
        );

    $this->actingAs($owner)
        ->post("/{$team->slug}/print-templates", printTemplatePayload())
        ->assertRedirect();

    $first = PrintTemplate::query()->where('team_id', $team->id)->first();
    expect($first)->not->toBeNull()
        ->and($first->is_default)->toBeTrue()
        ->and($first->layout['qr_mode'])->toBe('auto_login');

    $this->actingAs($owner)
        ->post("/{$team->slug}/print-templates", printTemplatePayload([], ['name' => 'Thermal slips', 'type' => 'thermal_voucher']))
        ->assertRedirect();

    $second = PrintTemplate::query()->where('team_id', $team->id)->where('name', 'Thermal slips')->first();
    expect($second->is_default)->toBeFalse();

    $this->actingAs($owner)
        ->post("/{$team->slug}/print-templates/{$second->id}/default")
        ->assertRedirect();

    expect($second->fresh()->is_default)->toBeTrue()
        ->and($first->fresh()->is_default)->toBeFalse()
        ->and(PrintTemplate::query()->where('team_id', $team->id)->where('is_default', true)->count())->toBe(1);
});

test('creating with is_default unsets the previous default', function () {
    [$team, $owner] = tenantWithUser();
    $first = PrintTemplate::factory()->for($team)->default()->create(['name' => 'First']);

    $this->actingAs($owner)
        ->post("/{$team->slug}/print-templates", printTemplatePayload([], ['name' => 'New default', 'is_default' => true]))
        ->assertRedirect();

    expect($first->fresh()->is_default)->toBeFalse()
        ->and(PrintTemplate::query()->where('team_id', $team->id)->where('is_default', true)->count())->toBe(1);
});

test('update cannot remove the only default and stores normalized layout', function () {
    [$team, $owner] = tenantWithUser();
    $template = PrintTemplate::factory()->for($team)->default()->create();

    $this->actingAs($owner)
        ->patch("/{$team->slug}/print-templates/{$template->id}", printTemplatePayload([
            'qr_mode' => 'wifi_join', 'per_page' => 4, 'qr_size' => 'large',
            'qr_error_correction' => 'H', 'show_rate_limit' => true, 'show_serial' => true,
            'accent_color' => '#AABBCC', 'footer_text' => 'Call us',
        ], ['name' => 'Renamed', 'is_default' => false]))
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Kept as the default'));

    $template->refresh();
    expect($template->name)->toBe('Renamed')
        ->and($template->is_default)->toBeTrue()
        ->and($template->layout['qr_mode'])->toBe('wifi_join')
        ->and($template->layout['qr_error_correction'])->toBe('H')
        ->and($template->layout['accent_color'])->toBe('#aabbcc')
        ->and($template->layout['show_rate_limit'])->toBeTrue();
});

test('invalid layout values are rejected', function () {
    [$team, $owner] = tenantWithUser();

    $this->actingAs($owner)
        ->post("/{$team->slug}/print-templates", printTemplatePayload(['per_page' => 3, 'accent_color' => 'red']))
        ->assertSessionHasErrors(['layout.per_page', 'layout.accent_color']);

    expect(PrintTemplate::query()->where('team_id', $team->id)->count())->toBe(0);
});

test('deleting the default promotes the oldest remaining template', function () {
    [$team, $owner] = tenantWithUser();
    $default = PrintTemplate::factory()->for($team)->default()->create(['name' => 'A default']);
    $next = PrintTemplate::factory()->for($team)->create(['name' => 'B next']);
    $third = PrintTemplate::factory()->for($team)->create(['name' => 'C third']);

    $this->actingAs($owner)
        ->delete("/{$team->slug}/print-templates/{$third->id}")
        ->assertRedirect();
    expect($default->fresh()->is_default)->toBeTrue();

    $this->actingAs($owner)
        ->delete("/{$team->slug}/print-templates/{$default->id}")
        ->assertRedirect();

    expect($next->fresh()->is_default)->toBeTrue();
    $this->assertDatabaseMissing('print_templates', ['id' => $default->id]);
});

test('cashiers cannot manage templates and cross-tenant templates are 404', function () {
    [$team, $owner] = tenantWithUser();
    $template = PrintTemplate::factory()->for($team)->default()->create();

    $cashier = User::factory()->create();
    $team->members()->attach($cashier, ['role' => TeamRole::Cashier->value]);

    $this->actingAs($cashier)
        ->get("/{$team->slug}/print-templates")
        ->assertForbidden();

    $this->actingAs($cashier)
        ->post("/{$team->slug}/print-templates", printTemplatePayload())
        ->assertForbidden();

    [$otherTeam] = tenantWithUser();
    $foreign = PrintTemplate::factory()->for($otherTeam)->default()->create();

    $this->actingAs($owner)
        ->patch("/{$team->slug}/print-templates/{$foreign->id}", printTemplatePayload())
        ->assertNotFound();

    $this->actingAs($owner)
        ->post("/{$team->slug}/print-templates/{$foreign->id}/default")
        ->assertNotFound();

    $this->actingAs($owner)
        ->delete("/{$team->slug}/print-templates/{$foreign->id}")
        ->assertNotFound();

    expect($template->fresh())->not->toBeNull();
});

test('voucher print uses explicit template and normalized legacy layouts', function () {
    [$team, $owner] = tenantWithUser();
    $plan = Plan::factory()->for($team)->create(['rate_limit' => '1M/1M']);
    $voucher = Voucher::factory()->for($team)->for($plan)->withPassword()->create();

    $default = PrintTemplate::factory()->for($team)->default()->create([
        'name' => 'Default A4',
        'layout' => ['qr_mode' => 'auto_login', 'per_page' => 12], // legacy partial layout
    ]);
    $thermal = PrintTemplate::factory()->for($team)->thermal()->create([
        'name' => 'Thermal',
        'layout' => [
            'qr_mode' => 'plain_code', 'per_page' => 1, 'qr_size' => 'large',
            'qr_error_correction' => 'H', 'show_rate_limit' => true, 'show_serial' => true, 'show_expiry' => true,
        ],
    ]);

    // No template param -> tenant default, legacy layout normalized.
    $this->actingAs($owner)
        ->get("/{$team->slug}/vouchers/print?ids={$voucher->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('template.id', $default->id)
            ->where('layout.per_page', 12)
            ->where('layout.qr_size', 'medium')
            ->where('layout.show_qr', true)
            ->where('vouchers.0.rateLimit', '1M/1M')
        );

    // Explicit template selection.
    $this->actingAs($owner)
        ->get("/{$team->slug}/vouchers/print?ids={$voucher->id}&template={$thermal->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('template.id', $thermal->id)
            ->where('templateType', 'thermal_voucher')
            ->where('layout.per_page', 1)
            ->where('layout.qr_error_correction', 'H')
            ->where('layout.show_rate_limit', true)
            ->where('layout.show_serial', true)
            ->where('vouchers.0.qrSvg', fn ($svg) => str_contains($svg, '<svg'))
        );

    $this->assertDatabaseHas('print_jobs', ['template_id' => $thermal->id, 'voucher_count' => 1]);

    // Unknown/other-tenant template ids are a hard 404, not a silent default.
    $this->actingAs($owner)
        ->get("/{$team->slug}/vouchers/print?ids={$voucher->id}&template=999999")
        ->assertNotFound();

    // PDF honors the same selection.
    $response = $this->actingAs($owner)
        ->get("/{$team->slug}/vouchers/print.pdf?ids={$voucher->id}&template={$thermal->id}");
    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('application/pdf');
});
