<?php

namespace Tests\Feature;

use App\Models\Paper;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class JournalDownloadTest extends TestCase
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
    private function workspaceWithPaper(array $paperOverrides = []): array
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();
        $paper = Paper::factory()->create(array_merge([
            'doi' => '10.1000/abc.123',
            'open_access' => true,
            'pdf_url' => 'https://example.org/papers/sample.pdf',
            'pdf_status' => 'available',
        ], $paperOverrides));
        $saved = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();

        return compact('user', 'project', 'paper', 'saved');
    }

    public function test_saved_paper_pdf_downloads_as_attachment(): void
    {
        $workspace = $this->workspaceWithPaper();

        Http::fake([
            'example.org/*' => Http::response('%PDF-1.4 fake-pdf', 200, ['Content-Type' => 'application/pdf']),
        ]);

        $response = $this->actingAs($workspace['user'])->get(route('projects.papers.download', [
            'project' => $workspace['project']->id,
            'savedPaper' => $workspace['saved']->id,
        ]));

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.pdf', $response->headers->get('Content-Disposition'));
        // BinaryFileResponse streams from disk: getContent() is false;
        // streamedContent() captures the streamed bytes.
        $this->assertSame('%PDF-1.4 fake-pdf', $response->streamedContent());
    }

    public function test_saved_paper_without_oa_pdf_redirects_with_honest_error(): void
    {
        $workspace = $this->workspaceWithPaper([
            'open_access' => false,
            'pdf_url' => null,
            'pdf_status' => 'unavailable',
        ]);

        Http::fake([
            'api.unpaywall.org/*' => Http::response(['status' => 404, 'message' => 'No OA location found.'], 404),
        ]);

        $response = $this->actingAs($workspace['user'])->get(route('projects.papers.download', [
            'project' => $workspace['project']->id,
            'savedPaper' => $workspace['saved']->id,
        ]));

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertStringContainsString('Tidak ada PDF open access', session('error'));
    }

    public function test_article_download_uses_live_lookup_and_unpaywall_fallback(): void
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        Http::fake([
            'api.crossref.org/*' => Http::response(['message' => [
                'DOI' => '10.1000/abc.123',
                'title' => ['Automated Literature Review with Language Models'],
                'author' => [['given' => 'Siti', 'family' => 'Aminah']],
                'issued' => ['date-parts' => [[2024, 5, 1]]],
                'type' => 'journal-article',
                'container-title' => ['Journal of Research Automation'],
                'publisher' => 'Example Publisher',
                'URL' => 'https://doi.org/10.1000/abc.123',
                // A PDF link from a non-OA record: the stored link is
                // ignored (OA gate) and Unpaywall supplies the PDF.
                'link' => [['URL' => 'https://example.org/paper.pdf', 'content-type' => 'application/pdf']],
            ]]),
            'api.unpaywall.org/*' => Http::response([
                'doi' => '10.1000/abc.123',
                'is_oa' => true,
                'best_oa_location' => ['url_for_pdf' => 'https://example.org/oa/sample.pdf'],
            ], 200),
            'example.org/oa/*' => Http::response('%PDF-1.4 oa-pdf', 200, ['Content-Type' => 'application/pdf']),
        ]);

        $response = $this->actingAs($user)->get(route('projects.articles.download', [
            'project' => $project->id,
            'provider' => 'crossref',
            'id' => '10.1000/abc.123',
        ]));

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('%PDF-1.4 oa-pdf', $response->streamedContent());
    }

    public function test_article_download_returns_429_as_json_when_rate_limited(): void
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        Http::fake([
            'api.crossref.org/*' => Http::response(['message' => [
                'DOI' => '10.1000/abc.123',
                'title' => ['Paper Tanpa OA'],
                'author' => [],
                'issued' => ['date-parts' => [[2024, 1, 1]]],
                'type' => 'journal-article',
                'container-title' => ['Journal X'],
                'publisher' => 'Publisher X',
                'URL' => 'https://doi.org/10.1000/abc.123',
            ]]),
            'api.unpaywall.org/*' => Http::response(['message' => 'Too many requests'], 429),
        ]);

        $response = $this->actingAs($user)->getJson(route('projects.articles.download', [
            'project' => $project->id,
            'provider' => 'crossref',
            'id' => '10.1000/abc.123',
        ]));

        $response->assertStatus(429);
        $response->assertJsonPath('message', 'Batas laju API unpaywall tercapai (HTTP 429). Too many requests');
    }

    public function test_article_download_unknown_article_returns_404(): void
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        Http::fake([
            'api.crossref.org/*' => Http::response(['message' => 'Not Found'], 404),
        ]);

        $this->actingAs($user)->getJson(route('projects.articles.download', [
            'project' => $project->id,
            'provider' => 'crossref',
            'id' => '10.9999/does-not-exist',
        ]))->assertStatus(404);
    }

    public function test_download_for_other_users_project_is_not_found(): void
    {
        $workspace = $this->workspaceWithPaper();
        $other = User::factory()->create();

        // App convention: a foreign project is 404 (existence is not leaked).
        $this->actingAs($other)->get(route('projects.papers.download', [
            'project' => $workspace['project']->id,
            'savedPaper' => $workspace['saved']->id,
        ]))->assertNotFound();
    }

    public function test_download_requires_login(): void
    {
        $workspace = $this->workspaceWithPaper();

        $this->get(route('projects.papers.download', [
            'project' => $workspace['project']->id,
            'savedPaper' => $workspace['saved']->id,
        ]))->assertRedirect(route('login'));
    }
}
