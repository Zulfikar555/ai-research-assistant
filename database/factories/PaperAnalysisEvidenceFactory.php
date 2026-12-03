<?php

namespace Database\Factories;

use App\Models\PaperAnalysis;
use App\Models\PaperAnalysisEvidence;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\PaperAnalysisEvidence>
 */
class PaperAnalysisEvidenceFactory extends Factory
{
    protected $model = PaperAnalysisEvidence::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'paper_analysis_id' => PaperAnalysis::factory(),
            'section' => 'results',
            'claim' => 'Akurasi meningkat 12%.',
            'locator' => 'abstrak',
            'quote' => 'akurasi meningkat 12%',
            'source_field' => 'abstract',
        ];
    }
}
