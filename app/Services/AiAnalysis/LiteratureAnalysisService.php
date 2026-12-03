<?php

namespace App\Services\AiAnalysis;

use App\Models\Paper;
use App\Models\PaperAnalysis;
use App\Models\PaperFullText;
use App\Models\ResearchProject;
use App\Services\AiAnalysis\Exceptions\LlmUnavailableException;
use Illuminate\Support\Facades\DB;

/**
 * Literature Analyst + Relevance Analyst (Fase 6, diperluas Fase 7).
 *
 * One async analysis per saved paper, based ONLY on the text that is
 * actually available: the extracted full text when a ready legal
 * open-access full text is passed in (Fase 7), the stored abstract when
 * present, otherwise the stored metadata. Full text is only ever claimed
 * when a PaperFullText row is ready — never from abstract/metadata.
 *
 * The LLM never invents metadata: it only receives stored metadata and
 * the stored abstract / extracted full text, and every extracted claim
 * must carry a verbatim quote, verified by the QualityChecker before
 * anything is saved.
 */
class LiteratureAnalysisService
{
    public function __construct(
        private readonly LlmClient $llm,
        private readonly QualityChecker $quality,
    ) {}

    /**
     * Scope of the text this paper can be analysed from. 'full_text' only
     * when a ready, usable extracted full text is supplied — the caller
     * must pass the PaperFullText record explicitly, so a full-text claim
     * can never slip in from an abstract/metadata-only paper.
     */
    public function inputScope(Paper $paper, ?PaperFullText $fullText = null): string
    {
        if ($fullText !== null && $fullText->isReady()) {
            return 'full_text';
        }

        return $paper->abstract !== null && trim($paper->abstract) !== '' ? 'abstract' : 'metadata';
    }

    /**
     * Full source text the LLM may quote from: title, authors, year,
     * journal/publisher, DOI, the abstract when present, and — for a
     * full-text analysis — the extracted full text, truncated to
     * ai.analysis.max_full_text_chars. Evidence matching runs against
     * this text.
     */
    public function sourceText(Paper $paper, ?PaperFullText $fullText = null): string
    {
        $parts = [
            'Judul: '.$paper->title,
            'Penulis: '.implode(', ', (array) ($paper->authors ?? [])),
            'Tahun: '.($paper->year ?? 'tidak tersedia'),
            'Jurnal/penerbit: '.($paper->source ?? $paper->publisher ?? 'tidak tersedia'),
            'DOI: '.($paper->doi ?? 'tidak tersedia'),
        ];

        if ($paper->abstract !== null && trim($paper->abstract) !== '') {
            $parts[] = 'Abstrak: '.$paper->abstract;
        }

        if ($fullText !== null && $fullText->isReady()) {
            $maxChars = max(1000, (int) config('ai.analysis.max_full_text_chars', 30000));
            $text = (string) $fullText->text;
            if (mb_strlen($text) > $maxChars) {
                $text = mb_substr($text, 0, $maxChars)."\n[…full text dipotong karena batas panjang…]";
            }
            $parts[] = 'Full text (diekstrak dari PDF open access legal):'."\n".$text;
        }

        return implode("\n", $parts);
    }

    /**
     * Run the analysis for one saved paper and persist the quality-checked
     * result (or a clear failed status). Pass a ready PaperFullText to
     * analyse from the extracted full text; otherwise the scope falls
     * back honestly to abstract/metadata. Throws only for LLM transport
     * problems (LlmUnavailableException / LlmRateLimitedException); a
     * quality failure is recorded on the analysis, not thrown.
     */
    public function analyze(PaperAnalysis $analysis, ?PaperFullText $fullText = null): void
    {
        $saved = $analysis->savedPaper;
        $paper = $saved->paper;
        $project = $saved->project;
        $scope = $this->inputScope($paper, $fullText);
        $sourceText = $this->sourceText($paper, $fullText);

        $raw = $this->llm->chat($this->messages($paper, $project, $scope), ['max_tokens' => 3000]);

        $parsed = LlmJsonParser::extractObject($raw);
        if ($parsed === null) {
            throw new LlmUnavailableException('LLM mengembalikan jawaban yang tidak dapat dibaca, coba lagi nanti.');
        }

        $report = $this->quality->checkAnalysis($parsed, $paper->toArray(), $sourceText);

        DB::transaction(function () use ($analysis, $report, $scope, $paper, $fullText): void {
            if ($report['status'] === 'failed') {
                $analysis->update([
                    'input_scope' => $scope,
                    'status' => 'failed',
                    'quality_status' => 'failed',
                    'quality_notes' => $report['notes'],
                    'error_message' => 'Analisis tidak menghasilkan klaim yang dapat diverifikasi dari sumber.',
                ]);

                return;
            }

            $analysis->update([
                'input_scope' => $scope,
                'status' => 'done',
                'summary' => $report['summary'],
                'methods' => $report['sections']['methods'],
                'sample' => $report['sections']['sample'],
                'results' => $report['sections']['results'],
                'limitations' => $report['sections']['limitations'],
                'relevance_score' => $report['relevance_score'],
                'relevance_reason' => $report['relevance_reason'],
                'quality_status' => $report['status'],
                'quality_notes' => $report['notes'] !== [] ? $report['notes'] : null,
                'error_message' => null,
            ]);

            $analysis->evidences()->delete();

            foreach ($report['sections'] as $section => $items) {
                foreach ($items as $item) {
                    $sourceField = $this->evidenceSourceField($item['evidence'], $paper, $fullText);
                    $analysis->evidences()->create([
                        'section' => $section,
                        'claim' => $item['claim'],
                        'locator' => QualityChecker::locatorFor($item['evidence'], $paper->abstract, $sourceField, $fullText !== null ? (string) $fullText->text : null),
                        'quote' => $item['evidence'],
                        'source_field' => $sourceField,
                    ]);
                }
            }
        });
    }

    private function evidenceSourceField(string $evidence, Paper $paper, ?PaperFullText $fullText = null): string
    {
        if ($fullText !== null && $fullText->isReady()
            && $this->quality->evidenceMatches($evidence, (string) $fullText->text)) {
            return 'full_text';
        }

        if ($paper->abstract !== null && trim($paper->abstract) !== ''
            && $this->quality->evidenceMatches($evidence, $paper->abstract)) {
            return 'abstract';
        }

        return 'metadata';
    }

    /** @return list<array{role: string, content: string}> */
    private function messages(Paper $paper, ResearchProject $project, string $scope): array
    {
        $maxChars = max(1000, (int) config('ai.analysis.max_input_chars', 8000));
        $maxClaims = max(1, (int) config('ai.analysis.max_claims_per_section', 3));

        $scopeNote = match ($scope) {
            'full_text' => 'Teks yang diberikan adalah FULL TEXT paper ini, diekstrak dari PDF open access legal. Analisis berdasarkan full text — kutipan bukti HARUS dari teks ini.',
            'abstract' => 'Teks yang diberikan adalah ABSTRAK paper ini. Analisis HANYA berdasarkan abstrak ini — jangan pernah mengklaim sudah membaca full text.',
            default => 'Paper ini TIDAK punya abstrak tersimpan. Analisis HANYA berdasarkan metadata (judul, penulis, tahun, jurnal, DOI) — jangan mengarang isi paper. Bagian metode/sampel/hasil/keterbatasan BOLEH kosong bila metadata tidak menyebutkannya.',
        };

        $paperText = $this->sourceText($paper);
        if (mb_strlen($paperText) > $maxChars) {
            $paperText = mb_substr($paperText, 0, $maxChars)."\n[…teks dipotong karena batas panjang…]";
        }

        $system = 'Kamu adalah asisten riset akademik. Jawab HANYA dengan satu objek JSON valid, tanpa teks lain. '
            .'Jangan pernah mengarang fakta, judul, DOI, penulis, atau sitasi. '
            .'Setiap klaim HARUS didukung kutipan VERBATIM dari teks yang diberikan (field "evidence" berisi kutipan persis dari teks, dalam bahasa aslinya). '
            .'Bila teks tidak menyebutkan sesuatu, kosongkan bagian itu — jangan menebak. '
            .'Klaim ditulis dalam Bahasa Indonesia; kutipan bukti tetap verbatim dari teks sumber.';

        $user = <<<PROMPT
            Topik proyek riset: {$project->title}
            Deskripsi proyek: {$project->description}

            {$scopeNote}

            Teks sumber (metadata + abstrak tersimpan):
            ---
            {$paperText}
            ---

            Analisis paper di atas dan kembalikan JSON dengan skema persis ini (maksimal {$maxClaims} butir per bagian):
            {
              "summary": "ringkasan 2-4 kalimat dari teks sumber, Bahasa Indonesia",
              "methods": [{"claim": "klaim tentang metode", "evidence": "kutipan verbatim dari teks"}],
              "sample": [{"claim": "klaim tentang sampel/subjek/data", "evidence": "kutipan verbatim dari teks"}],
              "results": [{"claim": "klaim tentang hasil", "evidence": "kutipan verbatim dari teks"}],
              "limitations": [{"claim": "klaim tentang keterbatasan", "evidence": "kutipan verbatim dari teks"}],
              "relevance": {"score": 0, "reason": "alasan singkat relevansi paper terhadap topik proyek, Bahasa Indonesia"}
            }
            "relevance.score" adalah bilangan bulat 0-100. Bagian yang tidak disebutkan teks HARUS berupa array kosong [].
            PROMPT;

        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ];
    }
}
