<?php

namespace Tests\Unit;

use App\Models\Paper;
use App\Services\AcademicSearch\AcademicApiClient;
use App\Services\AcademicSearch\Exceptions\ProviderRateLimitedException;
use App\Services\AiAnalysis\FullTextService;
use App\Services\AiAnalysis\PdfTextExtractor;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FullTextDownloadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'academic.cache_store' => 'array',
            'academic.providers.unpaywall.mailto' => 'test@example.org',
        ]);
    }

    private function service(): FullTextService
    {
        return new FullTextService(new AcademicApiClient, new PdfTextExtractor);
    }

    private function paper(array $overrides = []): Paper
    {
        return Paper::factory()->make(array_merge([
            'doi' => '10.1000/abc.123',
            'open_access' => false,
            'pdf_url' => null,
            'pdf_status' => 'unavailable',
        ], $overrides));
    }

    private function tempPath(): string
    {
        return tempnam(sys_get_temp_dir(), 'dl-test-');
    }

    public function test_download_returns_provider_pdf_and_writes_file(): void
    {
        Http::fake([
            'example.org/*' => Http::response('%PDF-1.4 fake-pdf', 200, ['Content-Type' => 'application/pdf']),
        ]);

        $path = $this->tempPath();

        try {
            $result = $this->service()->download($this->paper([
                'open_access' => true,
                'pdf_url' => 'https://example.org/papers/sample.pdf',
                'pdf_status' => 'available',
            ]), $path);

            $this->assertSame(['source' => 'provider', 'url' => 'https://example.org/papers/sample.pdf'], $result);
            $this->assertSame('%PDF-1.4 fake-pdf', file_get_contents($path));

            Http::assertNotSent(fn ($request) => str_contains($request->url(), 'unpaywall'));
        } finally {
            @unlink($path);
        }
    }

    public function test_download_falls_back_to_unpaywall_when_provider_fails(): void
    {
        Http::fake([
            'example.org/papers/*' => Http::response('Server error', 500),
            'api.unpaywall.org/*' => Http::response([
                'doi' => '10.1000/abc.123',
                'is_oa' => true,
                'best_oa_location' => ['url_for_pdf' => 'https://example.org/oa/sample.pdf'],
            ], 200),
            'example.org/oa/*' => Http::response('%PDF-1.4 oa-pdf', 200, ['Content-Type' => 'application/pdf']),
        ]);

        $path = $this->tempPath();

        try {
            $result = $this->service()->download($this->paper([
                'open_access' => true,
                'pdf_url' => 'https://example.org/papers/sample.pdf',
                'pdf_status' => 'available',
            ]), $path);

            $this->assertSame(['source' => 'unpaywall', 'url' => 'https://example.org/oa/sample.pdf'], $result);
            $this->assertSame('%PDF-1.4 oa-pdf', file_get_contents($path));
        } finally {
            @unlink($path);
        }
    }

    public function test_download_returns_unavailable_when_no_oa_pdf(): void
    {
        Http::fake([
            'api.unpaywall.org/*' => Http::response(['status' => 404, 'message' => 'No OA location found.'], 404),
        ]);

        $path = $this->tempPath();

        try {
            $result = $this->service()->download($this->paper(), $path);

            $this->assertSame('Tidak ada PDF open access untuk paper ini (bukan open access, atau tidak ada tautan PDF pada metadata).', $result['error']);
            $this->assertTrue($result['unavailable']);
        } finally {
            @unlink($path);
        }
    }

    public function test_download_rejects_html_landing_page(): void
    {
        Http::fake([
            'example.org/*' => Http::response('<html>landing page</html>', 200, ['Content-Type' => 'text/html']),
            'api.unpaywall.org/*' => Http::response(['status' => 404], 404),
        ]);

        $path = $this->tempPath();

        try {
            $result = $this->service()->download($this->paper([
                'open_access' => true,
                'pdf_url' => 'https://example.org/papers/sample.pdf',
                'pdf_status' => 'available',
            ]), $path);

            // One failed attempt (Unpaywall has no record): the single
            // honest error is returned, not a combined message.
            $this->assertStringContainsString('halaman web', $result['error']);
        } finally {
            @unlink($path);
        }
    }

    public function test_download_throws_on_unpaywall_rate_limit(): void
    {
        Http::fake([
            'api.unpaywall.org/*' => Http::response(['message' => 'Too many requests'], 429),
        ]);

        $path = $this->tempPath();

        try {
            $this->expectException(ProviderRateLimitedException::class);

            $this->service()->download($this->paper(), $path);
        } finally {
            @unlink($path);
        }
    }
}
