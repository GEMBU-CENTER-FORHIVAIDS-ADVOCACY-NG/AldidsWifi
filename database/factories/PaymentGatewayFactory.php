<?php

namespace Database\Factories;

use App\Enums\GatewayMode;
use App\Enums\GatewayProvider;
use App\Models\PaymentGateway;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentGateway>
 */
class PaymentGatewayFactory extends Factory
{
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'provider' => GatewayProvider::Paystack,
            'enabled' => true,
            'mode' => GatewayMode::Test,
            'public_key' => 'pk_test_'.fake()->bothify('????????????????????'),
            'secret_key' => 'sk_test_'.fake()->bothify('????????????????????abcd'),
            'webhook_secret' => 'whsec_test_1234',
        ];
    }
}
