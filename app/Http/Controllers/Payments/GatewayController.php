<?php

namespace App\Http\Controllers\Payments;

use App\Enums\GatewayProvider;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\PaymentGateway;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;
use Inertia\Response;

class GatewayController extends Controller
{
    public function index(Request $request): Response
    {
        $team = $this->routeTeam($request);

        $gateways = PaymentGateway::query()
            ->where('team_id', $team->id)
            ->get()
            ->map(fn (PaymentGateway $gateway) => $gateway->toPublicArray())
            ->values();

        return Inertia::render('payments/gateways', [
            'gateways' => $gateways,
            'reachability' => [
                'paystack' => $this->reachable('paystack'),
                'flutterwave' => $this->reachable('flutterwave'),
            ],
            'canManage' => $request->user()->hasTeamPermission($team, TeamPermission::GatewayManage),
            'webhookUrls' => [
                'paystack' => url("/webhooks/{$team->slug}/paystack"),
                'flutterwave' => url("/webhooks/{$team->slug}/flutterwave"),
            ],
        ]);
    }

    protected function reachable(string $provider): bool
    {
        return Cache::remember('gateway-reach-'.$provider, 60, function () use ($provider) {
            $url = $provider === 'flutterwave'
                ? 'https://api.flutterwave.com/v3/'
                : 'https://api.paystack.co/';

            try {
                Http::timeout(5)->acceptJson()->get($url);

                return true;
            } catch (\Throwable) {
                return false;
            }
        });
    }

    public function update(Request $request, string $current_team, string $provider, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::GatewayManage);

        $providerEnum = GatewayProvider::from($provider);

        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'mode' => ['required', 'in:test,live'],
            'public_key' => ['nullable', 'string', 'max:255'],
            'secret_key' => ['nullable', 'string', 'max:255'],
            'webhook_secret' => ['nullable', 'string', 'max:255'],
            'is_default' => ['nullable', 'boolean'],
            'min_amount' => ['nullable', 'numeric', 'min:0'],
            'max_amount' => ['nullable', 'numeric', 'min:0'],
            'fee_pass_through' => ['nullable', 'boolean'],
            'fee_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        if (isset($data['min_amount'], $data['max_amount']) && (float) $data['max_amount'] < (float) $data['min_amount']) {
            return $this->failure('Maximum amount must be greater than or equal to the minimum amount.', 'max_amount');
        }

        $gateway = PaymentGateway::query()->where('team_id', $team->id)->where('provider', $providerEnum->value)->first();

        $attributes = [
            'provider' => $providerEnum,
            'enabled' => (bool) ($data['enabled'] ?? false),
            'mode' => $data['mode'],
            'public_key' => $data['public_key'] ?? $gateway?->public_key,
        ];

        $extraUpdates = [];

        if (array_key_exists('is_default', $data)) {
            $extraUpdates['is_default'] = (bool) $data['is_default'];
        }
        if (array_key_exists('min_amount', $data)) {
            $extraUpdates['min_amount'] = $data['min_amount'] !== null ? round((float) $data['min_amount'], 2) : null;
        }
        if (array_key_exists('max_amount', $data)) {
            $extraUpdates['max_amount'] = $data['max_amount'] !== null ? round((float) $data['max_amount'], 2) : null;
        }
        if (array_key_exists('fee_pass_through', $data)) {
            $extraUpdates['fee_pass_through'] = (bool) $data['fee_pass_through'];
        }
        if (array_key_exists('fee_pct', $data)) {
            $extraUpdates['fee_pct'] = $data['fee_pct'] !== null ? round((float) $data['fee_pct'], 2) : null;
        }

        if ($extraUpdates !== []) {
            $existingExtra = $gateway !== null ? ($gateway->extra ?? []) : [];
            $attributes['extra'] = array_merge($existingExtra, $extraUpdates);
        }

        // Replace-key flow: blank/absent keeps the stored secret.
        if (! empty($data['secret_key'])) {
            $attributes['secret_key'] = $data['secret_key'];
        }
        if (! empty($data['webhook_secret'])) {
            $attributes['webhook_secret'] = $data['webhook_secret'];
        }

        $gateway = PaymentGateway::updateOrCreate(
            ['team_id' => $team->id, 'provider' => $providerEnum->value],
            $attributes,
        );

        // Only one default gateway per tenant.
        if (($attributes['extra']['is_default'] ?? false) === true) {
            PaymentGateway::query()->where('team_id', $team->id)
                ->where('provider', '!=', $providerEnum->value)
                ->get()
                ->each(function (PaymentGateway $other) {
                    $extra = $other->extra ?? [];
                    unset($extra['is_default']);
                    $other->update(['extra' => $extra ?: null]);
                });
        }

        if ($gateway->keyModeMismatch()) {
            return $this->failure('Key prefix does not match the selected mode (test/live).', 'secret_key');
        }

        $activity->log('gateway.updated', $team, $request->user(), $gateway, ['provider' => $providerEnum->value]);

        return $this->success(ucfirst($providerEnum->value).' settings saved.');
    }

    protected function success(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back()->with('success', $message);
    }

    protected function failure(string $message, string $key = 'gateway'): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return back()->withErrors([$key => $message]);
    }

    public function test(Request $request, string $current_team, string $provider): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::GatewayManage);

        $providerEnum = GatewayProvider::from($provider);
        $gateway = PaymentGateway::query()->where('team_id', $team->id)->where('provider', $providerEnum->value)->firstOrFail();

        if (empty($gateway->secret_key)) {
            return $this->failure('Set a secret key first, then test the connection.');
        }

        try {
            $response = match ($providerEnum) {
                GatewayProvider::Paystack => Http::withToken($gateway->secret_key)->timeout(10)
                    ->get('https://api.paystack.co/transaction', ['perPage' => 1]),
                GatewayProvider::Flutterwave => Http::withToken($gateway->secret_key)->timeout(10)
                    ->get('https://api.flutterwave.com/v3/transactions', [
                        'from' => now()->subDay()->toDateString(),
                        'to' => now()->toDateString(),
                    ]),
            };
        } catch (\Throwable $e) {
            return $this->failure('Could not reach gateway: '.$e->getMessage());
        }

        return $response->successful()
            ? $this->success(ucfirst($providerEnum->value).' connection OK — the saved key was accepted.')
            : $this->failure(ucfirst($providerEnum->value).' rejected the key (HTTP '.$response->status().'). Check the secret key and mode (test/live).');
    }
}
