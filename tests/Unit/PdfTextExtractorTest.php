<?php

namespace Tests\Unit;

use App\Services\AiAnalysis\PdfTextExtractor;
use Tests\TestCase;

class PdfTextExtractorTest extends TestCase
{
    private string $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixture = base_path('tests/Fixtures/sample.pdf');
    }

    public function test_extracts_text_from_fixture_pdf(): void
    {
        $extractor = new PdfTextExtractor();

        $text = $extractor->extract($this->fixture, tempnam(sys_get_temp_dir(), 'txt-'));

        $this->assertIsString($text);
        $this->assertStringContainsString('memakai survei daring terhadap 120 mahasiswa', $text);
        $this->assertStringContainsString('akurasi meningkat 12 persen', $text);
        $this->assertStringContainsString('sampel hanya dari satu universitas', $text);
    }

    public function test_missing_file_returns_null(): void
    {
        $extractor = new PdfTextExtractor();

        $this->assertNull($extractor->extract('/tmp/does-not-exist-12345.pdf', tempnam(sys_get_temp_dir(), 'txt-')));
    }

    public function test_missing_binary_is_not_available_and_extract_returns_null(): void
    {
        config(['ai.full_text.pdftotext_binary' => '/nonexistent/pdftotext']);

        $extractor = new PdfTextExtractor();

        $this->assertFalse($extractor->available());
        $this->assertNull($extractor->extract($this->fixture, tempnam(sys_get_temp_dir(), 'txt-')));
    }

    public function test_available_reports_true_for_installed_binary(): void
    {
        $this->assertTrue((new PdfTextExtractor)->available());
    }
}
