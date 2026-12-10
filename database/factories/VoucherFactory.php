<?php

namespace Database\Factories;

use App\Enums\VoucherStatus;
use App\Models\Plan;
use App\Models\Team;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Voucher>
 */
class VoucherFactory extends Factory
{
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'plan_id' => Plan::factory(),
            'batch_id' => null,
            'code' => strtoupper(Str::random(10)),
            'password' => null,
            'status' => VoucherStatus::Unused,
            'router_user_id' => null,
        ];
    }

    public function withPassword(): static
    {
        return $this->state(fn (array $attributes) => ['password' => Str::random(6)]);
    }

    public function sold(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => VoucherStatus::Sold,
            'sold_at' => now(),
        ]);
    }
}
