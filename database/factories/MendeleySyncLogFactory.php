<?php

namespace Database\Factories;

use App\Models\ResearchProject;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\MendeleySyncLog>
 */
class MendeleySyncLogFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'project_id' => ResearchProject::factory(),
            'saved_paper_id' => null,
            'direction' => 'import',
            'status' => 'done',
            'imported_count' => 0,
            'skipped_count' => 0,
            'failed_count' => 0,
            'message' => null,
        ];
    }
}
