<?php

namespace Tests\Unit;

use App\Models\Paper;
use App\Services\AcademicSearch\AcademicApiClient;
use App\Services\AiAnalysis\FullTextService;
use App\Services\AiAnalysis\PdfTextExtractor;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FullTextServiceTest extends TestCase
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

    public function test_resolve_prefers_stored_open_access_pdf_url(): void
    {
        Http::fake();

        $resolved = $this->service()->resolvePdfUrl($this->paper([
            'open_access' => true,
            'pdf_url' => 'https://example.org/papers/sample.pdf',
            'pdf_status' => 'available',
        ]));

        $this->assertSame([
            'url' => 'https://example.org/papers/sample.pdf',
            'source' => 'provider',
        ], $resolved);

        // No Unpaywall lookup was made for a paper that already has an OA link.
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'unpaywall'));
    }

    public function test_resolve_ignores_stored_pdf_url_when_not_open_access(): void
    {
        Http::fake([
            'api.unpaywall.org/*' => Http::response(['status' => 404, 'message' => 'No OA location found.'], 404),
        ]);

        $resolved = $this->service()->resolvePdfUrl($this->paper([
            'open_access' => false,
            'pdf_url' => 'https://example.org/papers/sample.pdf',
            'pdf_status' => 'available',
        ]));

        $this->assertNull($resolved);
    }

    public function test_resolve_via_unpaywall_when_open_access(): void
    {
        Http::fake([
            'api.unpaywall.org/*' => Http::response([
                'doi' => '10.1000/abc.123',
                'is_oa' => true,
                'best_oa_location' => [
                    'url_for_pdf' => 'https://example.org/oa/sample.pdf',
                    'license' => 'cc-by',
                ],
            ], 200),
        ]);

        $resolved = $this->service()->resolvePdfUrl($this->paper());

        $this->assertSame([
            'url' => 'https://example.org/oa/sample.pdf',
            'source' => 'unpaywall',
        ], $resolved);
    }

    public function test_resolve_returns_null_when_unpaywall_says_not_oa(): void
    {
        Http::fake([
            'api.unpaywall.org/*' => Http::response([
                'doi' => '10.1000/abc.123',
                'is_oa' => false,
                'best_oa_location' => null,
            ], 200),
        ]);

        $this->assertNull($this->service()->resolvePdfUrl($this->paper()));
    }

    public function test_resolve_returns_null_when_unpaywall_has_no_record(): void
    {
        Http::fake([
            'api.unpaywall.org/*' => Http::response(['status' => 404, 'message' => 'No OA location found.'], 404),
        ]);

        $this->assertNull($this->service()->resolvePdfUrl($this->paper()));
    }

    public function test_resolve_returns_null_when_unpaywall_pdf_url_missing(): void
    {
        Http::fake([
            'api.unpaywall.org/*' => Http::response([
                'doi' => '10.1000/abc.123',
                'is_oa' => true,
                'best_oa_location' => ['url_for_pdf' => null, 'url' => 'https://example.org/landing'],
            ], 200),
        ]);

        $this->assertNull($this->service()->resolvePdfUrl($this->paper()));
    }

    public function test_resolve_returns_null_without_doi_or_pdf_url(): void
    {
        Http::fake();

        $this->assertNull($this->service()->resolvePdfUrl($this->paper(['doi' => null])));

        Http::assertNothingSent();
    }
}
