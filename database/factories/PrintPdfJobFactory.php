<?php

namespace Database\Factories;

use App\Models\PrintPdfJob;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrintPdfJob>
 */
class PrintPdfJobFactory extends Factory
{
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'user_id' => User::factory(),
            'template_id' => null,
            'selection_label' => 'Selected vouchers',
            'voucher_ids' => [],
            'total' => 0,
            'processed' => 0,
            'status' => PrintPdfJob::STATUS_PENDING,
            'file_path' => null,
            'error' => null,
        ];
    }

    public function ready(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => PrintPdfJob::STATUS_READY,
            'finished_at' => now(),
        ]);
    }
}
