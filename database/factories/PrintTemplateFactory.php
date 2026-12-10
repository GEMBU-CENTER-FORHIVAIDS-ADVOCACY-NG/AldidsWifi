<?php

namespace Database\Factories;

use App\Enums\PrintTemplateType;
use App\Models\PrintTemplate;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrintTemplate>
 */
class PrintTemplateFactory extends Factory
{
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'name' => fake()->word().' '.fake()->word().' template',
            'type' => PrintTemplateType::A4Grid,
            'layout' => [
                'qr_mode' => 'auto_login',
                'per_page' => 12,
            ],
            'branding' => null,
            'is_default' => false,
        ];
    }

    public function default(): static
    {
        return $this->state(fn (array $attributes) => ['is_default' => true]);
    }

    public function thermal(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => PrintTemplateType::ThermalVoucher,
            'layout' => ['qr_mode' => 'auto_login', 'per_page' => 1],
        ]);
    }
}
