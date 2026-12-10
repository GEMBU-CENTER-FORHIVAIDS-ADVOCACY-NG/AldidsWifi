<?php

namespace Database\Factories;

use App\Models\Router;
use App\Models\RouterMetricSample;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RouterMetricSample>
 */
class RouterMetricSampleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'router_id' => Router::factory(),
            'cpu_load' => fake()->numberBetween(1, 60),
            'memory_used_pct' => fake()->randomFloat(2, 10, 80),
            'memory_total' => 268435456,
            'memory_free' => 134217728,
            'rx_bytes' => fake()->numberBetween(0, 1000000000),
            'tx_bytes' => fake()->numberBetween(0, 1000000000),
            'sampled_at' => now(),
        ];
    }
}
