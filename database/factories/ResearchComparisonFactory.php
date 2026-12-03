<?php

namespace Database\Factories;

use App\Models\ResearchComparison;
use App\Models\ResearchProject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\ResearchComparison>
 */
class ResearchComparisonFactory extends Factory
{
    protected $model = ResearchComparison::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'project_id' => ResearchProject::factory(),
            'saved_paper_ids' => [1, 2],
            'status' => 'done',
            'summary' => 'Ringkasan perbandingan contoh.',
            'comparison_table' => [
                'papers' => [],
                'rows' => [],
            ],
            'gap_candidates' => [],
            'quality_status' => 'passed',
            'quality_notes' => null,
            'error_message' => null,
        ];
    }
}
