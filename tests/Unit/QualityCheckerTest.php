<?php

namespace Tests\Unit;

use App\Services\AiAnalysis\LlmJsonParser;
use App\Services\AiAnalysis\QualityChecker;
use Tests\TestCase;

class QualityCheckerTest extends TestCase
{
    private function checker(): QualityChecker
    {
        return new QualityChecker;
    }

    /** @return array<string, mixed> */
    private function paper(): array
    {
        return [
            'title' => 'Survei Daring dan Akurasi Belajar',
            'authors' => ['Siti Aminah'],
            'year' => 2024,
            'doi' => '10.1000/abc.123',
            'source' => 'Journal of Research Automation',
            'publisher' => 'Example Publisher',
        ];
    }

    private function sourceText(): string
    {
        return 'Judul: Survei Daring dan Akurasi Belajar. '
            .'Penulis: Siti Aminah. Tahun: 2024. DOI: 10.1000/abc.123. '
            .'Abstrak: Penelitian ini memakai survei daring terhadap 120 mahasiswa. '
            .'Hasilnya menunjukkan akurasi meningkat 12% setelah intervensi. '
            .'Keterbatasan penelitian ini adalah sampel hanya dari satu universitas.';
    }

    /** @return array<string, mixed> */
    private function validParsed(): array
    {
        return [
            'summary' => 'Paper ini memakai survei daring dan menemukan akurasi meningkat 12%.',
            'methods' => [
                ['claim' => 'Penelitian memakai survei daring.', 'evidence' => 'memakai survei daring terhadap 120 mahasiswa'],
            ],
            'sample' => [
                ['claim' => 'Sampel 120 mahasiswa.', 'evidence' => 'terhadap 120 mahasiswa'],
            ],
            'results' => [
                ['claim' => 'Akurasi meningkat 12% setelah intervensi.', 'evidence' => 'akurasi meningkat 12% setelah intervensi'],
            ],
            'limitations' => [
                ['claim' => 'Sampel hanya dari satu universitas.', 'evidence' => 'sampel hanya dari satu universitas'],
            ],
            'relevance' => ['score' => 85, 'reason' => 'Topik sesuai dengan proyek.'],
        ];
    }

    public function test_valid_analysis_passes_with_all_claims_kept(): void
    {
        $report = $this->checker()->checkAnalysis($this->validParsed(), $this->paper(), $this->sourceText());

        $this->assertSame('passed', $report['status']);
        $this->assertCount(1, $report['sections']['methods']);
        $this->assertCount(1, $report['sections']['sample']);
        $this->assertCount(1, $report['sections']['results']);
        $this->assertCount(1, $report['sections']['limitations']);
        $this->assertSame(85, $report['relevance_score']);
        $this->assertSame([], $report['dropped']);
    }

    public function test_fabricated_evidence_is_dropped_and_flagged(): void
    {
        $parsed = $this->validParsed();
        $parsed['results'][] = [
            'claim' => 'Akurasi meningkat 99% di semua kampus.',
            'evidence' => 'akurasi meningkat 99% di semua kampus di Indonesia',
        ];

        $report = $this->checker()->checkAnalysis($parsed, $this->paper(), $this->sourceText());

        $this->assertSame('flagged', $report['status']);
        $this->assertCount(1, $report['sections']['results']);
        $this->assertCount(1, $report['dropped']);
        $this->assertSame('bukti tidak ditemukan pada sumber', $report['dropped'][0]['reason']);
        $this->assertSame('Akurasi meningkat 99% di semua kampus.', $report['dropped'][0]['claim']);
    }

    public function test_claim_without_evidence_is_dropped(): void
    {
        $parsed = $this->validParsed();
        $parsed['methods'][] = ['claim' => 'Penelitian memakai wawancara.', 'evidence' => ''];

        $report = $this->checker()->checkAnalysis($parsed, $this->paper(), $this->sourceText());

        $this->assertSame('flagged', $report['status']);
        $this->assertCount(1, $report['sections']['methods']);
        $this->assertSame('tanpa bukti', $report['dropped'][0]['reason']);
    }

    public function test_foreign_doi_is_stripped_from_summary(): void
    {
        $parsed = $this->validParsed();
        $parsed['summary'] = 'Lihat juga 10.9999/palsu.123 untuk detail. DOI paper ini 10.1000/abc.123.';

        $report = $this->checker()->checkAnalysis($parsed, $this->paper(), $this->sourceText());

        $this->assertSame('flagged', $report['status']);
        $this->assertStringNotContainsString('10.9999/palsu.123', $report['summary']);
        $this->assertStringContainsString('10.1000/abc.123', $report['summary']);
        $this->assertStringContainsString('[DOI dihapus', $report['summary']);
    }

    public function test_relevance_score_out_of_range_is_clamped(): void
    {
        $parsed = $this->validParsed();
        $parsed['relevance'] = ['score' => 250, 'reason' => 'Sangat relevan.'];

        $report = $this->checker()->checkAnalysis($parsed, $this->paper(), $this->sourceText());

        $this->assertSame('flagged', $report['status']);
        $this->assertSame(100, $report['relevance_score']);
    }

    public function test_missing_relevance_is_flagged_with_null_score(): void
    {
        $parsed = $this->validParsed();
        unset($parsed['relevance']);

        $report = $this->checker()->checkAnalysis($parsed, $this->paper(), $this->sourceText());

        $this->assertSame('flagged', $report['status']);
        $this->assertNull($report['relevance_score']);
    }

    public function test_no_verifiable_content_fails(): void
    {
        $parsed = [
            'summary' => '',
            'methods' => [['claim' => 'Klaim karangan.', 'evidence' => 'kutipan yang tidak ada']],
            'sample' => [],
            'results' => [],
            'limitations' => [],
            'relevance' => ['score' => 50, 'reason' => 'Cukup relevan.'],
        ];

        $report = $this->checker()->checkAnalysis($parsed, $this->paper(), $this->sourceText());

        $this->assertSame('failed', $report['status']);
        $this->assertNull($report['summary']);
        $this->assertSame([], $report['sections']['methods']);
    }

    public function test_evidence_matching_tolerates_a_dropped_word(): void
    {
        $checker = $this->checker();

        // Quote with one word dropped from the middle still matches.
        $this->assertTrue($checker->evidenceMatches(
            'akurasi meningkat setelah intervensi',
            $this->sourceText()
        ));

        // Word salad assembled from source words in wrong order does not.
        $this->assertFalse($checker->evidenceMatches(
            'universitas intervensi mahasiswa akurasi survei sampel',
            $this->sourceText()
        ));

        // A quote shorter than 10 characters cannot be verified.
        $this->assertFalse($checker->evidenceMatches('akurasi', $this->sourceText()));
    }

    public function test_comparison_gap_without_basis_is_dropped(): void
    {
        $papers = [
            ['saved_paper_id' => 1, 'paper_id' => 11, 'title' => 'Survei Daring dan Akurasi Belajar'],
            ['saved_paper_id' => 2, 'paper_id' => 22, 'title' => 'Model Bahasa untuk Tinjauan Literatur'],
        ];

        $gaps = [
            ['title' => 'Gap A', 'description' => 'Belum ada studi gabungan.', 'basis' => ['Survei Daring dan Akurasi Belajar']],
            ['title' => 'Gap B', 'description' => 'Tidak ada dasar.', 'basis' => ['Paper yang tidak dibandingkan']],
            ['title' => 'Gap C', 'description' => 'Basis kosong.', 'basis' => []],
        ];

        $report = $this->checker()->checkComparisonGaps($gaps, $papers);

        $this->assertSame('flagged', $report['status']);
        $this->assertCount(1, $report['kept']);
        $this->assertSame([1], $report['kept'][0]['basis_paper_ids']);
        $this->assertCount(2, $report['dropped']);
    }

    public function test_json_parser_extracts_object_from_fenced_reply(): void
    {
        $reply = "Berikut hasilnya:\n```json\n{\"summary\": \"ok\", \"methods\": []}\n```\nSemoga membantu.";

        $parsed = LlmJsonParser::extractObject($reply);

        $this->assertSame(['summary' => 'ok', 'methods' => []], $parsed);
    }

    public function test_json_parser_returns_null_for_non_json(): void
    {
        $this->assertNull(LlmJsonParser::extractObject('Maaf, saya tidak bisa menjawab.'));
        $this->assertNull(LlmJsonParser::extractObject(''));
    }
}
