<?php

namespace Database\Factories;

use App\Models\Plan;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Plan>
 */
class PlanFactory extends Factory
{
    public function definition(): array
    {
        $words = fake()->words(2, true);
        $name = is_array($words) ? implode(' ', $words) : $words;

        return [
            'team_id' => Team::factory(),
            'name' => ucwords($name).' Plan',
            'price' => fake()->randomFloat(2, 100, 5000),
            'currency' => 'NGN',
            'duration_minutes' => fake()->randomElement([60, 720, 1440, 10080]),
            'data_limit_bytes' => fake()->randomElement([null, 1073741824, 5368709120]),
            'rate_limit' => '5M/10M',
            'shared_users' => 1,
            'validity_days' => fake()->randomElement([1, 7, 30]),
            'router_profile_name' => Str::slug($name).'-profile',
            'active' => true,
            'sort' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => ['active' => false]);
    }
}
