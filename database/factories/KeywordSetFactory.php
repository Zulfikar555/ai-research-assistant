<?php

namespace Database\Factories;

use App\Models\ResearchProject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\KeywordSet>
 */
class KeywordSetFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => ResearchProject::factory(),
            'status' => 'done',
            'keywords_id' => ['termometri intraseluler', 'sensor fluoresen', 'biologi termal'],
            'keywords_en' => ['intracellular thermometry', 'fluorescent sensors', 'thermal biology'],
            'error_message' => null,
        ];
    }
}
