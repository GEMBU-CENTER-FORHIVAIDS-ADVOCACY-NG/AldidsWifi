<?php

namespace App\Payments;

use App\Enums\GatewayProvider;
use App\Models\PaymentGateway;
use RuntimeException;

class PaymentGatewayFactory
{
    public function make(PaymentGateway $config): PaymentGatewayDriver
    {
        return match ($config->provider) {
            GatewayProvider::Paystack => new PaystackDriver,
            GatewayProvider::Flutterwave => new FlutterwaveDriver,
        };
    }

    public function forProvider(GatewayProvider $provider, int $teamId): PaymentGatewayDriver
    {
        $config = PaymentGateway::query()
            ->withoutGlobalScope('tenant')
            ->where('team_id', $teamId)
            ->where('provider', $provider->value)
            ->where('enabled', true)
            ->first();

        if (! $config) {
            throw new RuntimeException("No enabled {$provider->value} gateway configured for this tenant.");
        }

        return $this->make($config);
    }

    public function configFor(GatewayProvider $provider, int $teamId): PaymentGateway
    {
        $config = PaymentGateway::query()
            ->withoutGlobalScope('tenant')
            ->where('team_id', $teamId)
            ->where('provider', $provider->value)
            ->first();

        if (! $config) {
            throw new RuntimeException("No {$provider->value} gateway configured for this tenant.");
        }

        return $config;
    }
}
