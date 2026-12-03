<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeSavedPaper;
use App\Models\Paper;
use App\Models\PaperAnalysis;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use App\Services\AiAnalysis\LlmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class PaperAnalysisTest extends TestCase
{
    use RefreshDatabase;

    private const ABSTRACT = 'Penelitian ini memakai survei daring terhadap 120 mahasiswa. '
        .'Hasilnya menunjukkan akurasi meningkat 12% setelah intervensi. '
        .'Keterbatasan penelitian ini adalah sampel hanya dari satu universitas.';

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
            'abstract' => self::ABSTRACT,
            'pdf_url' => null,
            'pdf_status' => 'unavailable',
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

    private function validReply(): string
    {
        return json_encode([
            'summary' => 'Paper ini memakai survei daring terhadap 120 mahasiswa dan menemukan akurasi meningkat 12% setelah intervensi.',
            'methods' => [
                ['claim' => 'Penelitian memakai survei daring.', 'evidence' => 'memakai survei daring terhadap 120 mahasiswa'],
            ],
            'sample' => [
                ['claim' => 'Sampel penelitian 120 mahasiswa.', 'evidence' => 'terhadap 120 mahasiswa'],
            ],
            'results' => [
                ['claim' => 'Akurasi meningkat 12% setelah intervensi.', 'evidence' => 'akurasi meningkat 12% setelah intervensi'],
            ],
            'limitations' => [
                ['claim' => 'Sampel hanya dari satu universitas.', 'evidence' => 'sampel hanya dari satu universitas'],
            ],
            'relevance' => ['score' => 85, 'reason' => 'Topik sesuai dengan topik proyek riset kopi.'],
        ], JSON_UNESCAPED_UNICODE);
    }

    public function test_store_runs_analysis_and_stores_evidences(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->bindFake([$this->validReply()]);

        $response = $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.analyses.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]));

        $response->assertCreated()->assertJson(['status' => 'queued']);

        $analysis = PaperAnalysis::firstOrFail();
        $this->assertSame('done', $analysis->status);
        $this->assertSame('abstract', $analysis->input_scope);
        $this->assertSame('passed', $analysis->quality_status);
        $this->assertSame(85, $analysis->relevance_score);
        $this->assertSame('Topik sesuai dengan topik proyek riset kopi.', $analysis->relevance_reason);
        $this->assertStringContainsString('survei daring', $analysis->summary);

        // Every kept claim has a row in the separate evidences table.
        $this->assertSame(4, $analysis->evidences()->count());
        $evidence = $analysis->evidences()->where('section', 'results')->firstOrFail();
        $this->assertSame('Akurasi meningkat 12% setelah intervensi.', $evidence->claim);
        $this->assertSame('akurasi meningkat 12% setelah intervensi', $evidence->quote);
        $this->assertSame('abstract', $evidence->source_field);
        $this->assertStringStartsWith('abstrak', $evidence->locator);
    }

    public function test_fabricated_evidence_is_dropped_and_analysis_flagged(): void
    {
        $ctx = $this->workspaceWithPaper();

        $reply = json_decode($this->validReply(), true);
        $reply['results'][] = [
            'claim' => 'Akurasi meningkat 99% di semua kampus.',
            'evidence' => 'akurasi meningkat 99% di semua kampus di Indonesia',
        ];
        $this->bindFake([json_encode($reply, JSON_UNESCAPED_UNICODE)]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.analyses.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertCreated();

        $analysis = PaperAnalysis::firstOrFail();
        $this->assertSame('done', $analysis->status);
        $this->assertSame('flagged', $analysis->quality_status);
        $this->assertSame(4, $analysis->evidences()->count());
        $this->assertStringNotContainsString('99%', json_encode($analysis->results));
        $this->assertNotNull($analysis->quality_notes);
        $this->assertStringContainsString('1 klaim dibuang', json_encode($analysis->quality_notes));
    }

    public function test_paper_without_abstract_uses_metadata_scope(): void
    {
        $ctx = $this->workspaceWithPaper(['abstract' => null]);

        $this->bindFake([json_encode([
            'summary' => 'Paper tentang survei daring dan akurasi belajar.',
            'methods' => [
                ['claim' => 'Paper bertopik survei daring dan akurasi belajar.', 'evidence' => 'Survei Daring dan Akurasi Belajar'],
            ],
            'sample' => [],
            'results' => [],
            'limitations' => [],
            'relevance' => ['score' => 70, 'reason' => 'Judul relevan dengan proyek.'],
        ], JSON_UNESCAPED_UNICODE)]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.analyses.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertCreated();

        $analysis = PaperAnalysis::firstOrFail();
        $this->assertSame('done', $analysis->status);
        $this->assertSame('metadata', $analysis->input_scope);
        $this->assertSame('metadata', $analysis->evidences()->firstOrFail()->source_field);
    }

    public function test_llm_unavailable_marks_analysis_failed_with_clear_message(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->bindFake([FakeLlmClient::unavailable()]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.analyses.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertCreated();

        $analysis = PaperAnalysis::firstOrFail();
        $this->assertSame('failed', $analysis->status);
        $this->assertSame('LLM tidak tersedia, coba lagi nanti.', $analysis->error_message);
    }

    public function test_rate_limit_releases_job_then_retry_succeeds(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = $this->bindFake([FakeLlmClient::rateLimited(1), $this->validReply()]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.analyses.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertCreated();

        // Sync driver does not re-run a released job: the analysis stays
        // queued, proving the release path was taken (not a failure).
        $analysis = PaperAnalysis::firstOrFail();
        $this->assertSame('queued', $analysis->status);
        $this->assertSame(1, $fake->calls);

        // A later worker run retries the same analysis and succeeds.
        AnalyzeSavedPaper::dispatch($analysis->id);

        $this->assertSame('done', $analysis->fresh()->status);
        $this->assertSame(2, $fake->calls);
    }

    public function test_show_page_renders_analysis_with_evidences(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->bindFake([$this->validReply()]);

        $response = $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.analyses.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]));
        $analysisId = $response->json('analysis_id');

        $this->actingAs($ctx['user'])
            ->get(route('projects.papers.analyses.show', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
                'analysis' => $analysisId,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Analyses/Show')
                ->where('analysis.status', 'done')
                ->where('analysis.input_scope', 'abstract')
                ->where('analysis.relevance_score', 85)
                ->has('evidences', 4)
            );
    }

    public function test_status_endpoint_returns_pollable_json(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->bindFake([$this->validReply()]);

        $response = $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.analyses.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]));
        $analysisId = $response->json('analysis_id');

        $this->actingAs($ctx['user'])
            ->getJson(route('projects.papers.analyses.status', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
                'analysis' => $analysisId,
            ]))
            ->assertOk()
            ->assertJson([
                'analysis_id' => $analysisId,
                'status' => 'done',
                'input_scope' => 'abstract',
                'quality_status' => 'passed',
            ]);
    }

    public function test_reanalysis_creates_new_row_and_keeps_history(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->bindFake([$this->validReply(), $this->validReply()]);

        $route = route('projects.papers.analyses.store', [
            'project' => $ctx['project']->id,
            'savedPaper' => $ctx['saved']->id,
        ]);

        $this->actingAs($ctx['user'])->postJson($route)->assertCreated();
        $this->actingAs($ctx['user'])->postJson($route)->assertCreated();

        $this->assertSame(2, PaperAnalysis::count());
    }

    public function test_running_analysis_is_returned_instead_of_new_one(): void
    {
        $ctx = $this->workspaceWithPaper();
        $running = PaperAnalysis::factory()
            ->for($ctx['saved'], 'savedPaper')
            ->create(['status' => 'running']);

        $response = $this->actingAs($ctx['user'])
            ->postJson(route('projects.papers.analyses.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]));

        $response->assertOk()
            ->assertJson(['analysis_id' => $running->id, 'status' => 'running', 'already_running' => true]);
        $this->assertSame(1, PaperAnalysis::count());
    }

    public function test_other_users_project_returns_404(): void
    {
        $ctx = $this->workspaceWithPaper();
        $other = User::factory()->create();

        $this->actingAs($other)
            ->postJson(route('projects.papers.analyses.store', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertNotFound();

        $analysis = PaperAnalysis::factory()->for($ctx['saved'], 'savedPaper')->create();

        $this->actingAs($other)
            ->get(route('projects.papers.analyses.show', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
                'analysis' => $analysis->id,
            ]))
            ->assertNotFound();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $ctx = $this->workspaceWithPaper();

        $this->post(route('projects.papers.analyses.store', [
            'project' => $ctx['project']->id,
            'savedPaper' => $ctx['saved']->id,
        ]))->assertRedirect(route('login'));
    }
}
