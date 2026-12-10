<?php

namespace Database\Factories;

use App\Enums\RouterDriver;
use App\Enums\RouterStatus;
use App\Models\Router;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Router>
 */
class RouterFactory extends Factory
{
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'name' => fake()->word().' router',
            'host' => fake()->unique()->ipv4(),
            'port' => 443,
            'driver' => RouterDriver::Rest,
            'username' => 'app-api',
            'password' => 'secret-password',
            'use_ssl' => true,
            'hotspot_dns_name' => 'hotspot.example.test',
            'status' => RouterStatus::Unknown,
        ];
    }

    public function online(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => RouterStatus::Online,
            'last_seen_at' => now(),
            'version' => '7.15.3',
            'identity' => 'test-router',
        ]);
    }
}
