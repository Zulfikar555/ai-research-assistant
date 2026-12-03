<?php

namespace Database\Factories;

use App\Models\Paper;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\SavedPaper>
 */
class SavedPaperFactory extends Factory
{
    protected $model = SavedPaper::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => ResearchProject::factory(),
            'paper_id' => Paper::factory(),
            'notes' => null,
        ];
    }
}
