<?php

namespace Tests\Feature;

use App\Jobs\SaveToMendeley;
use App\Models\MendeleyConnection;
use App\Models\MendeleySyncLog;
use App\Models\Paper;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use App\Services\Mendeley\MendeleyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AutoSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'academic.cache_store' => 'array',
            'academic.providers.*.interval_ms' => 0,
            'academic.providers.openalex.enabled' => true,
            'academic.providers.crossref.enabled' => true,
            'academic.providers.semantic_scholar.enabled' => true,
            'academic.providers.unpaywall.mailto' => 'test@example.org',
            'mendeley.helper_path' => '/definitely/not/here.py',
            'mendeley.client_id' => 'test-client-id',
            'mendeley.client_secret' => 'test-client-secret',
        ]);
    }

    private function connectOAuth(User $user, bool $autoSync = true): MendeleyConnection
    {
        return MendeleyConnection::factory()->for($user)->create([
            'source' => 'oauth',
            'status' => 'connected',
            'access_token' => 'token-1',
            'refresh_token' => 'refresh-1',
            'token_expires_at' => now()->addHour(),
            'auto_sync' => $autoSync,
        ]);
    }

    private function fakeCrossrefArticle(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response(['message' => [
                'DOI' => '10.1000/abc.123',
                'title' => ['Automated Literature Review with Language Models'],
                'author' => [['given' => 'Siti', 'family' => 'Aminah'], ['given' => 'Budi', 'family' => 'Santoso']],
                'issued' => ['date-parts' => [[2024, 5, 1]]],
                'type' => 'journal-article',
                'container-title' => ['Journal of Research Automation'],
                'publisher' => 'Example Publisher',
                'URL' => 'https://doi.org/10.1000/abc.123',
                'link' => [['URL' => 'https://example.org/paper.pdf', 'content-type' => 'application/pdf']],
            ]]),
        ]);
    }

    public function test_saving_dispatches_auto_sync_when_connected_and_toggle_on(): void
    {
        Queue::fake();
        $this->fakeCrossrefArticle();

        $user = User::factory()->create();
        $this->connectOAuth($user, true);
        $project = ResearchProject::factory()->for($user)->create();

        $response = $this->actingAs($user)->postJson(route('projects.papers.store', $project->id), [
            'provider' => 'crossref',
            'provider_id' => '10.1000/abc.123',
        ]);

        $response->assertCreated();

        $saved = SavedPaper::firstOrFail();

        Queue::assertPushed(SaveToMendeley::class, fn ($job) => $job->savedPaperId === $saved->id);
        $this->assertSame('mendeley', (new SaveToMendeley($saved->id))->queue);
        $this->assertDatabaseHas('mendeley_sync_logs', [
            'saved_paper_id' => $saved->id,
            'direction' => 'export',
            'status' => 'running',
        ]);
    }

    public function test_saving_does_not_dispatch_when_toggle_off(): void
    {
        Queue::fake();
        $this->fakeCrossrefArticle();

        $user = User::factory()->create();
        $this->connectOAuth($user, false);
        $project = ResearchProject::factory()->for($user)->create();

        $this->actingAs($user)->postJson(route('projects.papers.store', $project->id), [
            'provider' => 'crossref',
            'provider_id' => '10.1000/abc.123',
        ])->assertCreated();

        Queue::assertNotPushed(SaveToMendeley::class);
    }

    public function test_saving_does_not_dispatch_when_not_connected(): void
    {
        Queue::fake();
        $this->fakeCrossrefArticle();

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $this->actingAs($user)->postJson(route('projects.papers.store', $project->id), [
            'provider' => 'crossref',
            'provider_id' => '10.1000/abc.123',
        ])->assertCreated();

        Queue::assertNotPushed(SaveToMendeley::class);
    }

    public function test_saving_the_same_paper_twice_dispatches_only_once(): void
    {
        Queue::fake();
        $this->fakeCrossrefArticle();

        $user = User::factory()->create();
        $this->connectOAuth($user, true);
        $project = ResearchProject::factory()->for($user)->create();
        $payload = ['provider' => 'crossref', 'provider_id' => '10.1000/abc.123'];

        $this->actingAs($user)->postJson(route('projects.papers.store', $project->id), $payload)->assertCreated();
        $this->actingAs($user)->postJson(route('projects.papers.store', $project->id), $payload)->assertOk();

        Queue::assertPushed(SaveToMendeley::class, 1);
    }

    public function test_job_saves_to_oauth_mendeley_and_records_document_id(): void
    {
        $user = User::factory()->create();
        $this->connectOAuth($user, true);
        $project = ResearchProject::factory()->for($user)->create();
        $paper = Paper::factory()->create([
            'doi' => '10.1000/abc.123',
            'title' => 'Automated Literature Review with Language Models',
            'authors' => ['Siti Aminah', 'Budi Santoso'],
            'year' => 2024,
            'source' => 'Journal of Research Automation',
        ]);
        $saved = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();

        Http::fake([
            'api.mendeley.com/documents' => Http::response(['id' => 'doc-123'], 201),
        ]);

        (new SaveToMendeley($saved->id))->handle(app(MendeleyService::class));

        $this->assertSame('doc-123', $saved->fresh()->mendeley_document_id);
        $this->assertDatabaseHas('mendeley_sync_logs', [
            'saved_paper_id' => $saved->id,
            'direction' => 'export',
            'status' => 'done',
        ]);

        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/documents')
                && ($request->header('Authorization')[0] ?? '') === 'Bearer token-1'
                && ($request->header('Content-Type')[0] ?? '') === 'application/vnd.mendeley-document.1+json'
                && $request->data()['identifiers']['doi'] === '10.1000/abc.123';
        });
    }

    public function test_job_reuses_document_id_for_same_paper_without_new_api_call(): void
    {
        $user = User::factory()->create();
        $this->connectOAuth($user, true);
        $project = ResearchProject::factory()->for($user)->create();
        $otherProject = ResearchProject::factory()->for($user)->create();
        $paper = Paper::factory()->create(['doi' => '10.1000/abc.123']);

        $first = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create([
            'mendeley_document_id' => 'doc-123',
        ]);
        $second = SavedPaper::factory()->for($otherProject, 'project')->for($paper, 'paper')->create();

        Http::fake();

        (new SaveToMendeley($second->id))->handle(app(MendeleyService::class));

        $this->assertSame('doc-123', $second->fresh()->mendeley_document_id);

        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/documents'));
    }

    public function test_job_failure_is_logged_and_never_fatal(): void
    {
        $user = User::factory()->create();
        $this->connectOAuth($user, true);
        $project = ResearchProject::factory()->for($user)->create();
        $paper = Paper::factory()->create(['doi' => '10.1000/abc.123']);
        $saved = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();

        Http::fake([
            'api.mendeley.com/documents' => Http::response(['message' => 'Server error'], 500),
        ]);

        // The job must not throw: a failed sync is a log row, not a crash.
        (new SaveToMendeley($saved->id))->handle(app(MendeleyService::class));

        $this->assertNull($saved->fresh()->mendeley_document_id);
        $this->assertDatabaseHas('mendeley_sync_logs', [
            'saved_paper_id' => $saved->id,
            'direction' => 'export',
            'status' => 'failed',
        ]);
    }

    public function test_job_skips_missing_saved_paper(): void
    {
        Http::fake();

        (new SaveToMendeley(999999))->handle(app(MendeleyService::class));

        $this->assertTrue(true); // No exception, no HTTP call.
        Http::assertNothingSent();
    }
}
