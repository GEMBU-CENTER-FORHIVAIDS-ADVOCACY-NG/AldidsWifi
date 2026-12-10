<?php

use App\Enums\PaymentStatus;
use App\Enums\SaleStatus;
use App\Models\PaymentGateway;
use App\Models\Plan;
use App\Models\Sale;
use App\Models\Team;
use App\Payments\FlutterwaveDriver;
use App\Payments\PaystackDriver;
use App\Support\SecretMask;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

function gatewayTeam(float $price = 1000, string $provider = 'paystack'): array
{
    [$team, $user] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create(['price' => $price]);
    $gateway = PaymentGateway::factory()->for($team)->create([
        'provider' => $provider,
        'enabled' => true,
        'mode' => 'test',
        'secret_key' => $provider === 'paystack' ? 'sk_test_1234567890abcd' : 'FLWSECK_TEST-1234abcd',
        'webhook_secret' => 'whsecret1234',
    ]);

    return [$team, $user, $plan, $gateway];
}

test('secrets are masked and never exposed raw', function () {
    [, , , $gateway] = gatewayTeam();

    $public = $gateway->toPublicArray();

    expect($public['maskedSecretKey'])->toContain('****')
        ->and($public['maskedSecretKey'])->toEndWith('abcd')
        ->and(collect($public)->values())->not->toContain('sk_test_1234567890abcd');
    expect(SecretMask::mask('sk_live_xxxxwxyz'))->toBe('sk_live_****wxyz');
});

test('paystack webhook signature uses HMAC-SHA512 of raw body', function () {
    [, , , $gateway] = gatewayTeam();
    $driver = new PaystackDriver;
    $body = '{"event":"charge.success"}';
    $signature = hash_hmac('sha512', $body, $gateway->secret_key);

    expect($driver->verifyWebhookSignature($body, $signature, $gateway))->toBeTrue()
        ->and($driver->verifyWebhookSignature($body, 'bad', $gateway))->toBeFalse();
});

test('flutterwave webhook signature compares verif hash', function () {
    [, , , $gateway] = gatewayTeam(provider: 'flutterwave');
    $driver = new FlutterwaveDriver;

    expect($driver->verifyWebhookSignature('{}', 'whsecret1234', $gateway))->toBeTrue()
        ->and($driver->verifyWebhookSignature('{}', 'nope', $gateway))->toBeFalse();
});

test('portal purchase initializes paystack checkout and callback completes sale once', function () {
    [$team, , $plan, $gateway] = gatewayTeam(price: 1000);

    Http::fake([
        'api.paystack.co/transaction/initialize' => Http::response([
            'status' => true,
            'data' => ['authorization_url' => 'https://checkout.paystack.com/test123', 'reference' => 'x'],
        ], 200),
    ]);

    $this->post("/p/{$team->slug}/purchase", [
        'plan_id' => $plan->id,
        'provider' => 'paystack',
        'email' => 'ada@example.com',
        'phone' => '08030000000',
    ])->assertRedirect('https://checkout.paystack.com/test123');

    $sale = Sale::query()->withoutGlobalScope('tenant')->where('team_id', $team->id)->first();
    expect($sale->status)->toBe(SaleStatus::Pending);

    Http::fake([
        'api.paystack.co/transaction/verify/*' => Http::response([
            'status' => true,
            'data' => [
                'status' => 'success',
                'amount' => 100000,
                'currency' => 'NGN',
                'reference' => $sale->reference,
                'fees' => 1500,
            ],
        ], 200),
    ]);

    $this->get("/p/{$team->slug}/payment/callback?reference={$sale->reference}")
        ->assertOk();

    $sale->refresh();
    expect($sale->status)->toBe(SaleStatus::Paid)
        ->and($sale->receipt_no)->not->toBeNull()
        ->and($sale->payments()->where('status', PaymentStatus::Confirmed->value)->count())->toBe(1)
        ->and($sale->items()->whereNotNull('voucher_id')->count())->toBe(1);

    // Idempotent: second callback does not create another payment.
    $this->get("/p/{$team->slug}/payment/callback?reference={$sale->reference}")->assertOk();
    expect($sale->fresh()->payments()->count())->toBe(1);
});

test('callback with mismatched amount does not complete sale', function () {
    [$team, , $plan] = gatewayTeam(price: 1000);

    Http::fake([
        'api.paystack.co/transaction/initialize' => Http::response([
            'status' => true,
            'data' => ['authorization_url' => 'https://checkout.paystack.com/x', 'reference' => 'x'],
        ], 200),
    ]);

    $this->post("/p/{$team->slug}/purchase", [
        'plan_id' => $plan->id,
        'provider' => 'paystack',
        'email' => 'ada@example.com',
    ])->assertRedirect('https://checkout.paystack.com/x');

    $sale = Sale::query()->withoutGlobalScope('tenant')->where('team_id', $team->id)->first();

    Http::fake([
        'api.paystack.co/transaction/verify/*' => Http::response([
            'status' => true,
            'data' => [
                'status' => 'success',
                'amount' => 50000, // tampered / underpaid
                'currency' => 'NGN',
                'reference' => $sale->reference,
            ],
        ], 200),
    ]);

    $this->get("/p/{$team->slug}/payment/callback?reference={$sale->reference}")->assertOk();

    expect($sale->fresh()->status)->toBe(SaleStatus::Pending);
});

test('webhook with valid signature completes sale', function () {
    [$team, , $plan, $gateway] = gatewayTeam(price: 500);

    $sale = Sale::create([
        'team_id' => $team->id,
        'channel' => 'portal',
        'status' => SaleStatus::Pending,
        'subtotal' => 500,
        'total' => 500,
        'currency' => 'NGN',
        'reference' => 'PS-WEBHOOK123',
    ]);
    $sale->items()->create([
        'team_id' => $team->id, 'plan_id' => $plan->id, 'qty' => 1,
        'unit_price' => 500, 'line_total' => 500,
    ]);

    Http::fake([
        'api.paystack.co/transaction/verify/*' => Http::response([
            'status' => true,
            'data' => ['status' => 'success', 'amount' => 50000, 'currency' => 'NGN', 'reference' => 'PS-WEBHOOK123', 'fees' => 750],
        ], 200),
    ]);

    $body = json_encode(['event' => 'charge.success', 'data' => ['reference' => 'PS-WEBHOOK123']]);
    $signature = hash_hmac('sha512', $body, $gateway->secret_key);

    $this->call('POST', "/webhooks/{$team->slug}/paystack", [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_x-paystack-signature' => $signature,
    ], $body)->assertOk()->assertJson(['received' => true]);

    expect($sale->fresh()->status)->toBe(SaleStatus::Paid);
});

test('gateway test connection reports success with a visible message', function () {
    [$team, $owner] = tenantWithUser();
    PaymentGateway::factory()->for($team)->create([
        'provider' => 'paystack',
        'enabled' => true,
        'secret_key' => 'sk_test_1234567890abcd',
    ]);

    Http::fake([
        'api.paystack.co/transaction*' => Http::response(['status' => true, 'message' => 'Transactions retrieved', 'data' => []], 200),
    ]);

    $this->actingAs($owner)
        ->post("/{$team->slug}/payments/gateways/paystack/test")
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'connection OK'))
        ->assertInertiaFlash('toast.type', 'success');

    // Banner data reaches the page on the follow-up GET.
    $this->actingAs($owner)
        ->get("/{$team->slug}/payments/gateways")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('flash.success', fn ($v) => is_string($v) && str_contains($v, 'connection OK'))
        );
});

test('gateway test connection reports failure when the key is rejected', function () {
    [$team, $owner] = tenantWithUser();
    PaymentGateway::factory()->for($team)->create([
        'provider' => 'paystack',
        'enabled' => true,
        'secret_key' => 'sk_test_badbadbadbad',
    ]);

    Http::fake([
        'api.paystack.co/transaction*' => Http::response(['status' => false, 'message' => 'Invalid key'], 401),
    ]);

    $this->actingAs($owner)
        ->post("/{$team->slug}/payments/gateways/paystack/test")
        ->assertRedirect()
        ->assertSessionHasErrors('gateway')
        ->assertInertiaFlash('toast.type', 'error');
});

test('gateway update saves settings and reports success', function () {
    [$team, $owner] = tenantWithUser();

    $this->actingAs($owner)
        ->patch("/{$team->slug}/payments/gateways/paystack", [
            'enabled' => true,
            'mode' => 'test',
            'public_key' => 'pk_test_abc',
            'secret_key' => 'sk_test_newkey1234wxyz',
        ])
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'settings saved'))
        ->assertInertiaFlash('toast.type', 'success');

    $this->assertDatabaseHas('payment_gateways', [
        'team_id' => $team->id,
        'provider' => 'paystack',
        'mode' => 'test',
        'public_key' => 'pk_test_abc',
    ]);
});

test('portal purchase returns an Inertia location visit for Inertia requests', function () {
    // Regression: a plain redirect()->away() is followed by Inertia's
    // XHR and dies on CORS at the cross-domain checkout ("nothing
    // happens" on Pay). Inertia::location() must answer 409 +
    // X-Inertia-Location for Inertia requests so the browser does a
    // hard navigation instead.
    [$team, , $plan] = gatewayTeam(price: 500);

    Http::fake([
        'api.paystack.co/transaction/initialize' => Http::response([
            'status' => true,
            'data' => ['authorization_url' => 'https://checkout.paystack.com/abc123', 'reference' => 'x'],
        ], 200),
    ]);

    $this->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
        ->post("/p/{$team->slug}/purchase", [
            'plan_id' => $plan->id,
            'provider' => 'paystack',
            'email' => 'ada@example.com',
        ])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://checkout.paystack.com/abc123');
});

test('payments admin list shows payments and hides other tenants', function () {
    [$team, $owner] = tenantWithUser();
    $otherTeam = Team::factory()->create();
    app(TenantContext::class)->set($team);
    $plan = Plan::factory()->for($team)->create(['price' => 500]);

    $sale = Sale::factory()->for($team)->create(['channel' => 'pos', 'total' => 500]);
    $sale->payments()->create([
        'team_id' => $team->id, 'method' => 'cash', 'amount' => 500,
        'status' => 'confirmed', 'confirmed_at' => now(),
    ]);
    $otherSale = Sale::factory()->for($otherTeam)->create(['channel' => 'pos', 'total' => 999]);
    $otherSale->payments()->create([
        'team_id' => $otherTeam->id, 'method' => 'cash', 'amount' => 999,
        'status' => 'confirmed', 'confirmed_at' => now(),
    ]);

    $this->actingAs($owner)
        ->get("/{$team->slug}/payments")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('payments/index')
            ->has('payments.data', 1)
            ->where('payments.data.0.method', 'cash')
            ->where('payments.data.0.amount', '500.00')
        );
});

test('payments reverify completes a pending gateway sale', function () {
    [$team, $owner, $plan, $gateway] = gatewayTeam(price: 500);

    $sale = Sale::create([
        'team_id' => $team->id, 'channel' => 'portal', 'status' => 'pending',
        'subtotal' => 500, 'total' => 500, 'currency' => 'NGN', 'reference' => 'PS-REVERIFY1',
    ]);
    $sale->items()->create([
        'team_id' => $team->id, 'plan_id' => $plan->id, 'qty' => 1,
        'unit_price' => 500, 'line_total' => 500,
    ]);
    $payment = $sale->payments()->create([
        'team_id' => $team->id, 'method' => 'paystack', 'amount' => 500,
        'status' => 'pending', 'reference' => 'PS-REVERIFY1',
    ]);

    Http::fake([
        'api.paystack.co/transaction/verify/*' => Http::response([
            'status' => true,
            'data' => ['status' => 'success', 'amount' => 50000, 'currency' => 'NGN', 'reference' => 'PS-REVERIFY1', 'fees' => 0],
        ], 200),
    ]);

    $this->actingAs($owner)
        ->post("/{$team->slug}/payments/{$payment->id}/reverify")
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Payment confirmed'));

    expect($sale->fresh()->status)->toBe(SaleStatus::Paid);
});

test('manual mark-paid requires a reason and provisions the sale', function () {
    [$team, $owner, $plan] = gatewayTeam(price: 500);

    $sale = Sale::create([
        'team_id' => $team->id, 'channel' => 'portal', 'status' => 'pending',
        'subtotal' => 500, 'total' => 500, 'currency' => 'NGN', 'reference' => 'PS-MANUAL01',
    ]);
    $sale->items()->create([
        'team_id' => $team->id, 'plan_id' => $plan->id, 'qty' => 1,
        'unit_price' => 500, 'line_total' => 500,
    ]);

    $this->actingAs($owner)
        ->post("/{$team->slug}/payments/{$sale->id}/mark-paid", [])
        ->assertSessionHasErrors('reason');

    $this->actingAs($owner)
        ->post("/{$team->slug}/payments/{$sale->id}/mark-paid", ['reason' => 'Customer paid cash at the shop'])
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Marked as paid'));

    expect($sale->fresh()->status)->toBe(SaleStatus::Paid)
        ->and($sale->fresh()->payments()->where('status', 'confirmed')->count())->toBe(1)
        ->and($sale->fresh()->receipt_no)->not->toBeNull();
});

test('only one gateway can be default and reachability is reported', function () {
    [$team, $owner] = tenantWithUser();
    $paystack = PaymentGateway::factory()->for($team)->create([
        'provider' => 'paystack', 'enabled' => true,
        'extra' => ['is_default' => true],
    ]);
    $flutterwave = PaymentGateway::factory()->for($team)->create([
        'provider' => 'flutterwave', 'enabled' => true,
        'extra' => null,
    ]);

    $this->actingAs($owner)
        ->patch("/{$team->slug}/payments/gateways/flutterwave", [
            'enabled' => true,
            'mode' => 'test',
            'is_default' => true,
        ])
        ->assertRedirect();

    expect(data_get($flutterwave->fresh()->extra, 'is_default'))->toBeTrue()
        ->and(data_get($paystack->fresh()->extra, 'is_default'))->not->toBeTrue();

    Http::fake([
        'api.paystack.co/*' => Http::response([], 404),
        'api.flutterwave.com/*' => Http::response([], 404),
    ]);

    $this->actingAs($owner)
        ->get("/{$team->slug}/payments/gateways")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('reachability.paystack', true)
            ->where('reachability.flutterwave', true)
        );
});

test('webhook with invalid signature is rejected', function () {
    [$team] = gatewayTeam();

    $body = json_encode(['data' => ['reference' => 'PS-X']]);

    $this->call('POST', "/webhooks/{$team->slug}/paystack", [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_x-paystack-signature' => 'invalid',
    ], $body)->assertUnauthorized();
});
