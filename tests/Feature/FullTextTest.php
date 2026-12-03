<?php

namespace Tests\Feature;

use App\Models\Paper;
use App\Models\PaperFullText;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use App\Services\AiAnalysis\LiteratureAnalysisService;
use App\Services\AiAnalysis\LlmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class FullTextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'academic.cache_store' => 'array',
            'academic.providers.unpaywall.mailto' => 'test@example.org',
        ]);
    }

    /** @return array{user: User, project: ResearchProject, paper: Paper, saved: SavedPaper} */
    private function workspaceWithPaper(array $overrides = []): array
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create(['title' => 'Riset Kopi']);

        $paper = Paper::factory()->create(array_merge([
            'doi' => '10.1000/abc.123',
            'title' => 'Survei Daring dan Akurasi Belajar',
            'title_key' => 'surveidaringdanakurasibelajar',
            'authors' => ['Siti Aminah'],
            'year' => 2024,
            'publisher' => 'Example Publisher',
            'source' => 'Journal of Research Automation',
            'abstract' => 'Abstrak singkat tentang penelitian ini.',
            'pdf_url' => null,
            'pdf_status' => 'unavailable',
            'open_access' => false,
        ], $overrides));

        $saved = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();

        return ['user' => $user, 'project' => $project, 'paper' => $paper, 'saved' => $saved];
    }

    private function bindFake(array $script): FakeLlmClient
    {
        $fake = new FakeLlmClient($script);
        $this->app->bind(LlmClient::class, fn () => $fake);

        return $fake;
    }

    private function pdfFixture(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/sample.pdf'));
    }

    private function fakePdf(string $urlPattern = 'example.org/*'): void
    {
        Http::fake([
            $urlPattern => Http::response($this->pdfFixture(), 200, ['Content-Type' => 'application/pdf']),
        ]);
    }

    public function test_store_fetches_from_provider_pdf_url(): void
    {
        // The fixture extracts ~200 chars; lower the bar for this test.
        config(['ai.full_text.min_text_chars' => 50]);
        $ctx = $this->workspaceWithPaper([
            'open_access' => true,
            'pdf_url' => 'https://example.org/papers/sample.pdf',
            'pdf_status' => 'available',
        ]);
        $this->fakePdf();

        $response = $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.fulltext.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]));

        $response->assertCreated()->assertJson(['status' => 'pending']);

        $record = PaperFullText::firstOrFail();
        $this->assertSame('ready', $record->status);
        $this->assertSame('provider', $record->source);
        $this->assertSame('https://example.org/papers/sample.pdf', $record->source_url);
        $this->assertStringContainsString('memakai survei daring terhadap 120 mahasiswa', (string) $record->text);
        $this->assertGreaterThan(0, $record->text_chars);
        $this->assertNull($record->error_message);

        // No Unpaywall lookup was made for a paper that already has an OA link.
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'unpaywall'));
    }

    public function test_store_fails_when_extracted_text_too_short(): void
    {
        $ctx = $this->workspaceWithPaper([
            'open_access' => true,
            'pdf_url' => 'https://example.org/papers/sample.pdf',
            'pdf_status' => 'available',
        ]);
        $this->fakePdf();

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.fulltext.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertCreated();

        $record = PaperFullText::firstOrFail();
        $this->assertSame('failed', $record->status);
        $this->assertStringContainsString('terlalu pendek', (string) $record->error_message);
    }

    public function test_store_fetches_via_unpaywall_when_no_stored_pdf_url(): void
    {
        config(['ai.full_text.min_text_chars' => 50]);
        $ctx = $this->workspaceWithPaper();
        Http::fake([
            'api.unpaywall.org/*' => Http::response([
                'doi' => '10.1000/abc.123',
                'is_oa' => true,
                'best_oa_location' => [
                    'url_for_pdf' => 'https://example.org/oa/sample.pdf',
                    'license' => 'cc-by',
                ],
            ], 200),
            'example.org/*' => Http::response($this->pdfFixture(), 200, ['Content-Type' => 'application/pdf']),
        ]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.fulltext.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertCreated();

        $record = PaperFullText::firstOrFail();
        $this->assertSame('ready', $record->status);
        $this->assertSame('unpaywall', $record->source);
        $this->assertSame('https://example.org/oa/sample.pdf', $record->source_url);
    }

    public function test_store_falls_back_to_unpaywall_when_provider_pdf_fails(): void
    {
        // Mirrors the real nature.com case: the stored provider link hangs
        // (idp transit redirect), Unpaywall points at the direct PDF.
        config(['ai.full_text.min_text_chars' => 50]);
        $ctx = $this->workspaceWithPaper([
            'open_access' => true,
            'pdf_url' => 'https://example.org/papers/sample.pdf',
            'pdf_status' => 'available',
        ]);
        Http::fake([
            'api.unpaywall.org/*' => Http::response([
                'doi' => '10.1000/abc.123',
                'is_oa' => true,
                'best_oa_location' => [
                    'url_for_pdf' => 'https://example.org/oa/sample.pdf',
                    'license' => 'cc-by',
                ],
            ], 200),
            'example.org/papers/*' => function () {
                throw new ConnectionException('cURL error 28: Operation timed out after 60002 milliseconds with 0 bytes received');
            },
            'example.org/oa/*' => Http::response($this->pdfFixture(), 200, ['Content-Type' => 'application/pdf']),
        ]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.fulltext.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertCreated();

        $record = PaperFullText::firstOrFail();
        $this->assertSame('ready', $record->status);
        $this->assertSame('unpaywall', $record->source);
        $this->assertSame('https://example.org/oa/sample.pdf', $record->source_url);
        $this->assertStringContainsString('memakai survei daring terhadap 120 mahasiswa', (string) $record->text);
    }

    public function test_store_fails_honestly_when_both_pdf_sources_fail(): void
    {
        $ctx = $this->workspaceWithPaper([
            'open_access' => true,
            'pdf_url' => 'https://example.org/papers/sample.pdf',
            'pdf_status' => 'available',
        ]);
        Http::fake([
            'api.unpaywall.org/*' => Http::response([
                'doi' => '10.1000/abc.123',
                'is_oa' => true,
                'best_oa_location' => [
                    'url_for_pdf' => 'https://example.org/oa/sample.pdf',
                    'license' => 'cc-by',
                ],
            ], 200),
            'example.org/papers/*' => function () {
                throw new ConnectionException('cURL error 28: Operation timed out');
            },
            'example.org/oa/*' => Http::response('Server error', 500),
        ]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.fulltext.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertCreated();

        $record = PaperFullText::firstOrFail();
        $this->assertSame('failed', $record->status);
        $this->assertStringContainsString('Semua sumber PDF gagal', (string) $record->error_message);
        $this->assertStringContainsString('provider:', (string) $record->error_message);
        $this->assertStringContainsString('unpaywall:', (string) $record->error_message);
    }

    public function test_store_unavailable_when_unpaywall_says_not_oa(): void
    {
        $ctx = $this->workspaceWithPaper();
        Http::fake([
            'api.unpaywall.org/*' => Http::response([
                'doi' => '10.1000/abc.123',
                'is_oa' => false,
                'best_oa_location' => null,
            ], 200),
        ]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.fulltext.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertCreated();

        $record = PaperFullText::firstOrFail();
        $this->assertSame('unavailable', $record->status);
        $this->assertStringContainsString('Tidak ada PDF open access', (string) $record->error_message);
    }

    public function test_store_unavailable_when_unpaywall_has_no_record(): void
    {
        $ctx = $this->workspaceWithPaper();
        Http::fake([
            'api.unpaywall.org/*' => Http::response(['status' => 404, 'message' => 'No OA location found.'], 404),
        ]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.fulltext.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertCreated();

        $record = PaperFullText::firstOrFail();
        $this->assertSame('unavailable', $record->status);
    }

    public function test_store_fails_when_link_is_a_web_page_not_a_pdf(): void
    {
        $ctx = $this->workspaceWithPaper([
            'open_access' => true,
            'pdf_url' => 'https://example.org/papers/sample.pdf',
            'pdf_status' => 'available',
        ]);
        Http::fake([
            'example.org/*' => Http::response('<html><body>landing page</body></html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.fulltext.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertCreated();

        $record = PaperFullText::firstOrFail();
        $this->assertSame('failed', $record->status);
        $this->assertStringContainsString('bukan file PDF', (string) $record->error_message);
    }

    public function test_store_fails_when_pdftotext_is_missing(): void
    {
        config(['ai.full_text.min_text_chars' => 50, 'ai.full_text.pdftotext_binary' => '/nonexistent/pdftotext']);
        $ctx = $this->workspaceWithPaper([
            'open_access' => true,
            'pdf_url' => 'https://example.org/papers/sample.pdf',
            'pdf_status' => 'available',
        ]);
        $this->fakePdf();

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.fulltext.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertCreated();

        $record = PaperFullText::firstOrFail();
        $this->assertSame('failed', $record->status);
        $this->assertStringContainsString('pdftotext', (string) $record->error_message);
    }

    public function test_full_text_analysis_uses_full_text_scope_and_evidences(): void
    {
        $ctx = $this->workspaceWithPaper();
        PaperFullText::factory()->for($ctx['paper'], 'paper')->create();

        $this->bindFake([json_encode([
            'summary' => 'Paper ini memakai survei daring terhadap 120 mahasiswa dan menemukan akurasi meningkat 12 persen setelah intervensi.',
            'methods' => [
                ['claim' => 'Penelitian memakai survei daring.', 'evidence' => 'memakai survei daring terhadap 120 mahasiswa'],
            ],
            'sample' => [
                ['claim' => 'Sampel penelitian 120 mahasiswa.', 'evidence' => 'terhadap 120 mahasiswa'],
            ],
            'results' => [
                ['claim' => 'Akurasi meningkat 12 persen setelah intervensi.', 'evidence' => 'akurasi meningkat 12 persen setelah intervensi'],
            ],
            'limitations' => [
                ['claim' => 'Sampel hanya dari satu universitas.', 'evidence' => 'sampel hanya dari satu universitas'],
            ],
            'relevance' => ['score' => 90, 'reason' => 'Sangat relevan dengan topik proyek.'],
        ], JSON_UNESCAPED_UNICODE)]);

        $response = $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.analyses.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]), ['full_text' => true]);

        $response->assertCreated()->assertJson(['input_scope' => 'full_text']);

        $analysis = \App\Models\PaperAnalysis::firstOrFail();
        $this->assertSame('done', $analysis->status);
        $this->assertSame('full_text', $analysis->input_scope);
        $this->assertSame('passed', $analysis->quality_status);
        $this->assertSame(4, $analysis->evidences()->count());

        $evidence = $analysis->evidences()->where('section', 'methods')->firstOrFail();
        $this->assertSame('full_text', $evidence->source_field);
        $this->assertStringStartsWith('full text (karakter', $evidence->locator);
    }

    public function test_full_text_analysis_without_full_text_returns_422(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->bindFake([]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.analyses.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]), ['full_text' => true])
            ->assertUnprocessable()
            ->assertJson(['full_text_available' => false]);

        $this->assertSame(0, \App\Models\PaperAnalysis::count());
    }

    public function test_short_full_text_falls_back_to_abstract_scope(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fullText = PaperFullText::factory()->for($ctx['paper'], 'paper')->create([
            'status' => 'ready',
            'text' => 'pendek',
            'text_chars' => 6,
        ]);

        $service = app(LiteratureAnalysisService::class);

        $this->assertFalse($fullText->isReady());
        $this->assertSame('abstract', $service->inputScope($ctx['paper'], $fullText));
    }

    public function test_store_returns_ready_when_already_ready(): void
    {
        $ctx = $this->workspaceWithPaper();
        PaperFullText::factory()->for($ctx['paper'], 'paper')->create();

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.fulltext.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertOk()
            ->assertJson(['already_ready' => true, 'status' => 'ready']);

        $this->assertSame(1, PaperFullText::count());
    }

    public function test_status_endpoint_returns_current_state(): void
    {
        $ctx = $this->workspaceWithPaper();
        PaperFullText::factory()->for($ctx['paper'], 'paper')->create(['status' => 'ready']);

        $this->actingAs($ctx['user'])
            ->getJson(route('projects.papers.fulltext.status', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertOk()
            ->assertJson(['status' => 'ready']);

        $this->actingAs($ctx['user'])
            ->getJson(route('projects.papers.fulltext.status', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id + 999,
            ]))
            ->assertNotFound();
    }

    public function test_other_users_project_returns_404(): void
    {
        $ctx = $this->workspaceWithPaper();
        $other = User::factory()->create();

        $this->actingAs($other)
            ->postJson(route('projects.papers.fulltext.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertNotFound();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $ctx = $this->workspaceWithPaper();

        $this->postJson(route('projects.papers.fulltext.store', [
            'project' => $ctx['project']->id,
            'savedPaper' => $ctx['saved']->id,
        ]))
            ->assertUnauthorized();
    }
}
