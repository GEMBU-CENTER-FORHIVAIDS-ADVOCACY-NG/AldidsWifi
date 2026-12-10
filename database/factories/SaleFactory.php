<?php

namespace Database\Factories;

use App\Enums\SaleChannel;
use App\Enums\SaleStatus;
use App\Models\Sale;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Sale>
 */
class SaleFactory extends Factory
{
    public function definition(): array
    {
        $total = fake()->randomFloat(2, 100, 5000);

        return [
            'team_id' => Team::factory(),
            'receipt_no' => null,
            'channel' => SaleChannel::Pos,
            'status' => SaleStatus::Paid,
            'subtotal' => $total,
            'discount' => 0,
            'tax' => 0,
            'total' => $total,
            'currency' => 'NGN',
        ];
    }
}
