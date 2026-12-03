<?php

namespace App\Services\AiAnalysis;

use App\Models\ResearchComparison;
use App\Models\SavedPaper;
use App\Services\AiAnalysis\Exceptions\LlmUnavailableException;
use Illuminate\Database\Eloquent\Collection;

/**
 * Literature comparison + research-gap candidates (Fase 6).
 *
 * The comparison TABLE is built deterministically from the papers' existing
 * AI analyses — no LLM is involved in the table itself. The LLM is only
 * asked for a synthesis summary and gap CANDIDATES grounded in the
 * compared papers; every candidate must reference at least one compared
 * paper (QualityChecker), and candidates are always labelled as such.
 */
class ResearchComparisonService
{
    public function __construct(
        private readonly LlmClient $llm,
        private readonly QualityChecker $quality,
    ) {}

    /**
     * Build the comparison for papers that already have a finished analysis.
     * Throws only for LLM transport problems; a quality failure is recorded
     * on the comparison, not thrown.
     */
    public function build(ResearchComparison $comparison): void
    {
        /** @var Collection<int, SavedPaper> $savedPapers */
        $savedPapers = SavedPaper::whereIn('id', $comparison->paperIds())
            ->with(['paper', 'latestAnalysis'])
            ->get()
            ->filter(fn (SavedPaper $saved) => $saved->latestAnalysis !== null
                && $saved->latestAnalysis->status === 'done')
            ->values();

        if ($savedPapers->count() < 2) {
            $comparison->update([
                'status' => 'failed',
                'quality_status' => 'failed',
                'error_message' => 'Perbandingan butuh minimal 2 paper dengan analisis AI yang sudah selesai.',
            ]);

            return;
        }

        $table = $this->buildTable($savedPapers);

        $raw = $this->llm->chat($this->messages($comparison->project->title, $comparison->project->description, $table), ['max_tokens' => 3000]);

        $parsed = LlmJsonParser::extractObject($raw);
        if ($parsed === null) {
            throw new LlmUnavailableException('LLM mengembalikan jawaban yang tidak dapat dibaca, coba lagi nanti.');
        }

        $papersMeta = $savedPapers->map(fn (SavedPaper $saved) => [
            'saved_paper_id' => $saved->id,
            'paper_id' => $saved->paper_id,
            'title' => $saved->paper->title,
        ])->all();

        $gapCheck = $this->quality->checkComparisonGaps(
            is_array($parsed['gaps'] ?? null) ? $parsed['gaps'] : [],
            $papersMeta
        );

        $summary = is_string($parsed['summary'] ?? null) ? trim($parsed['summary']) : '';
        $summary = $summary !== '' ? mb_substr($summary, 0, 3000) : null;

        $notes = [];
        if ($gapCheck['dropped'] !== []) {
            $notes[] = count($gapCheck['dropped']).' kandidat gap dibuang karena tidak merujuk paper yang dibandingkan.';
        }

        $qualityStatus = $gapCheck['status'];
        if ($summary === null) {
            $qualityStatus = 'failed';
            $notes[] = 'LLM tidak memberikan ringkasan perbandingan.';
        }

        if ($qualityStatus === 'failed') {
            $comparison->update([
                'status' => 'failed',
                'quality_status' => 'failed',
                'quality_notes' => $notes,
                'error_message' => 'Perbandingan tidak menghasilkan ringkasan yang dapat ditampilkan.',
            ]);

            return;
        }

        $comparison->update([
            'status' => 'done',
            'summary' => $summary,
            'comparison_table' => $table,
            'gap_candidates' => $gapCheck['kept'],
            'quality_status' => $qualityStatus,
            'quality_notes' => $notes !== [] ? $notes : null,
            'error_message' => null,
        ]);
    }

    /** @param  Collection<int, SavedPaper>  $savedPapers @return array<string, mixed> */
    private function buildTable(Collection $savedPapers): array
    {
        $papers = $savedPapers->map(fn (SavedPaper $saved) => [
            'saved_paper_id' => $saved->id,
            'paper_id' => $saved->paper_id,
            'title' => $saved->paper->title,
            'authors' => $saved->paper->authors ?? [],
            'year' => $saved->paper->year,
            'doi' => $saved->paper->doi,
            'relevance_score' => $saved->latestAnalysis->relevance_score,
        ])->values()->all();

        $aspects = [
            'methods' => 'Metode',
            'sample' => 'Sampel',
            'results' => 'Hasil',
            'limitations' => 'Keterbatasan',
        ];

        $rows = [];
        foreach ($aspects as $key => $label) {
            $cells = [];
            foreach ($savedPapers as $saved) {
                $claims = $saved->latestAnalysis->sectionClaims($key);
                $cells[(string) $saved->id] = $claims === []
                    ? '—'
                    : implode(' | ', array_map(fn (array $claim) => $claim['claim'], $claims));
            }
            $rows[] = ['aspect' => $label, 'key' => $key, 'cells' => $cells];
        }

        $relevanceCells = [];
        foreach ($savedPapers as $saved) {
            $relevanceCells[(string) $saved->id] = $saved->latestAnalysis->relevance_score !== null
                ? $saved->latestAnalysis->relevance_score.'/100'
                : '—';
        }
        $rows[] = ['aspect' => 'Relevansi terhadap topik proyek', 'key' => 'relevance', 'cells' => $relevanceCells];

        return ['papers' => $papers, 'rows' => $rows];
    }

    /** @param  array<string, mixed>  $table @return list<array{role: string, content: string}> */
    private function messages(?string $topic, ?string $description, array $table): array
    {
        $maxGaps = max(1, (int) config('ai.comparison.max_gaps', 5));

        $lines = [];
        foreach ($table['papers'] as $paper) {
            $lines[] = '- ['.$paper['saved_paper_id'].'] '.$paper['title']
                .' ('.($paper['year'] ?? 'tahun tidak tersedia').')'
                .' — relevansi '.($paper['relevance_score'] ?? '—').'/100';
        }
        foreach ($table['rows'] as $row) {
            $lines[] = '';
            $lines[] = $row['aspect'].':';
            foreach ($row['cells'] as $savedPaperId => $cell) {
                $lines[] = '  ['.$savedPaperId.'] '.$cell;
            }
        }
        $tableText = implode("\n", $lines);

        $system = 'Kamu adalah asisten riset akademik. Jawab HANYA dengan satu objek JSON valid, tanpa teks lain. '
            .'Jangan pernah mengarang fakta, judul, DOI, atau sitasi. '
            .'Kandidat gap HANYA boleh berasal dari perbandingan paper yang diberikan dan HARUS merujuk papernya di field "basis" (tulis judul paper persis seperti yang diberikan). '
            .'Kandidat gap adalah dugaan untuk diteliti lebih lanjut, BUKAN fakta. Tulis dalam Bahasa Indonesia.';

        $user = <<<PROMPT
            Topik proyek riset: {$topic}
            Deskripsi proyek: {$description}

            Tabel perbandingan (dibuat dari hasil analisis AI tiap paper):
            ---
            {$tableText}
            ---

            Buat ringkasan perbandingan dan usulkan maksimal {$maxGaps} kandidat research gap dari perbandingan di atas. Kembalikan JSON dengan skema persis ini:
            {
              "summary": "ringkasan perbandingan 3-5 kalimat, Bahasa Indonesia",
              "gaps": [{"title": "judul singkat kandidat gap", "description": "penjelasan 1-3 kalimat", "basis": ["judul paper persis seperti di tabel"]}]
            }
            Bila tidak ada gap yang jelas dari perbandingan, kembalikan "gaps": [] — jangan mengarang.
            PROMPT;

        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ];
    }
}
