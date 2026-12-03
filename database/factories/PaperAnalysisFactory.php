<?php

namespace Database\Factories;

use App\Models\PaperAnalysis;
use App\Models\SavedPaper;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\PaperAnalysis>
 */
class PaperAnalysisFactory extends Factory
{
    protected $model = PaperAnalysis::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'saved_paper_id' => SavedPaper::factory(),
            'input_scope' => 'abstract',
            'status' => 'done',
            'summary' => 'Ringkasan contoh dari abstrak paper.',
            'methods' => [
                ['claim' => 'Penelitian memakai survei daring.', 'evidence' => 'survei daring'],
            ],
            'sample' => [],
            'results' => [
                ['claim' => 'Akurasi meningkat 12%.', 'evidence' => 'akurasi meningkat 12%'],
            ],
            'limitations' => [],
            'relevance_score' => 85,
            'relevance_reason' => 'Topik paper sesuai dengan topik proyek.',
            'quality_status' => 'passed',
            'quality_notes' => null,
            'error_message' => null,
        ];
    }
}
