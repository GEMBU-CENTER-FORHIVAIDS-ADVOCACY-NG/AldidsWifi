<?php

namespace Database\Factories;

use App\Models\CashShift;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CashShift>
 */
class CashShiftFactory extends Factory
{
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'cashier_id' => User::factory(),
            'opened_at' => now(),
            'opening_float' => 0,
        ];
    }
}
