<?php

namespace Database\Factories;

use App\Models\Plan;
use App\Models\Team;
use App\Models\User;
use App\Models\VoucherBatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VoucherBatch>
 */
class VoucherBatchFactory extends Factory
{
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'plan_id' => Plan::factory(),
            'quantity' => 10,
            'prefix' => null,
            'code_length' => 10,
            'created_by' => User::factory(),
            'printed_count' => 0,
        ];
    }
}
