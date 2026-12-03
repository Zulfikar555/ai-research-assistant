<?php

namespace Database\Factories;

use App\Models\ExportHistory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\ExportHistory>
 */
class ExportHistoryFactory extends Factory
{
    protected $model = ExportHistory::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'format' => fake()->randomElement(['ris', 'bibtex']),
            'paper_count' => fake()->numberBetween(0, 12),
            'exported_at' => fake()->dateTimeBetween('-1 week', 'now'),
        ];
    }
}
