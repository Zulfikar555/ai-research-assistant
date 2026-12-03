<?php

namespace Database\Factories;

use App\Models\Paper;
use App\Services\AcademicSearch\PaperNormalizer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Paper>
 */
class PaperFactory extends Factory
{
    protected $model = Paper::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = fake()->sentence(6);

        return [
            'doi' => '10.1000/'.fake()->unique()->bothify('??##.####'),
            'title_key' => PaperNormalizer::titleKey($title),
            'title' => $title,
            'authors' => [fake()->name(), fake()->name()],
            'year' => fake()->numberBetween(2015, 2026),
            'publisher' => fake()->company(),
            'source' => fake()->sentence(3),
            'abstract' => fake()->paragraph(),
            'pdf_url' => null,
            'pdf_status' => 'limited',
            'open_access' => false,
            'provider' => 'crossref',
            'provider_id' => null,
        ];
    }
}
