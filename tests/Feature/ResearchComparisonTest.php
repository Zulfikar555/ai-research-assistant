<?php

namespace Tests\Feature;

use App\Jobs\BuildResearchComparison;
use App\Models\Paper;
use App\Models\PaperAnalysis;
use App\Models\ResearchComparison;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use App\Services\AiAnalysis\LlmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class ResearchComparisonTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{user: User, project: ResearchProject, saved: list<SavedPaper>} */
    private function workspaceWithAnalysedPapers(): array
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create(['title' => 'Riset Kopi']);

        $titles = [
            'Survei Daring dan Akurasi Belajar',
            'Model Bahasa untuk Tinjauan Literatur',
        ];

        $saved = [];
        foreach ($titles as $index => $title) {
            $paper = Paper::factory()->create([
                'doi' => '10.1000/cmp.'.($index + 1),
                'title' => $title,
                'authors' => ['Siti Aminah'],
                'year' => 2024,
                'abstract' => 'Abstrak contoh untuk perbandingan.',
            ]);
            $entry = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();
            PaperAnalysis::factory()->for($entry, 'savedPaper')->create([
                'status' => 'done',
                'quality_status' => 'passed',
                'methods' => [
                    ['claim' => 'Paper '.($index + 1).' memakai metode A.', 'evidence' => 'metode A'],
                ],
                'sample' => [],
                'results' => [
                    ['claim' => 'Paper '.($index + 1).' menemukan hasil B.', 'evidence' => 'hasil B'],
                ],
                'limitations' => [],
                'relevance_score' => 80 + $index * 5,
                'relevance_reason' => 'Relevan.',
            ]);
            $saved[] = $entry;
        }

        return ['user' => $user, 'project' => $project, 'saved' => $saved];
    }

    private function bindFake(array $script): FakeLlmClient
    {
        $fake = new FakeLlmClient($script);
        $this->app->bind(LlmClient::class, fn () => $fake);

        return $fake;
    }

    private function comparisonReply(): string
    {
        return json_encode([
            'summary' => 'Paper pertama memakai survei daring, paper kedua memakai model bahasa. Keduanya relevan untuk tinjauan literatur.',
            'gaps' => [
                [
                    'title' => 'Studi gabungan survei dan model bahasa',
                    'description' => 'Belum ada studi yang menggabungkan survei daring dengan model bahasa.',
                    'basis' => ['Survei Daring dan Akurasi Belajar'],
                ],
                [
                    'title' => 'Gap tanpa dasar',
                    'description' => 'Tidak merujuk paper yang dibandingkan.',
                    'basis' => ['Paper yang tidak dibandingkan'],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE);
    }

    public function test_store_builds_table_from_analyses_and_checks_gaps(): void
    {
        $ctx = $this->workspaceWithAnalysedPapers();
        $this->bindFake([$this->comparisonReply()]);

        $response = $this->actingAs($ctx['user'])
            ->post(route('projects.comparisons.store', $ctx['project']->id), [
                'saved_paper_ids' => [$ctx['saved'][0]->id, $ctx['saved'][1]->id],
            ]);

        $response->assertRedirect();

        $comparison = ResearchComparison::firstOrFail();
        $this->assertSame('done', $comparison->status);
        $this->assertSame('flagged', $comparison->quality_status);
        $this->assertCount(2, $comparison->comparison_table['papers']);
        $this->assertCount(5, $comparison->comparison_table['rows']);

        // Methods row comes from the stored analyses, not from the LLM.
        $methodsRow = collect($comparison->comparison_table['rows'])->firstWhere('key', 'methods');
        $this->assertStringContainsString('metode A', $methodsRow['cells'][(string) $ctx['saved'][0]->id]);

        // Only the gap with a real basis survives; the baseless one is dropped.
        $this->assertCount(1, $comparison->gap_candidates);
        $this->assertSame('Studi gabungan survei dan model bahasa', $comparison->gap_candidates[0]['title']);
        $this->assertSame([$ctx['saved'][0]->id], $comparison->gap_candidates[0]['basis_paper_ids']);
        $this->assertStringContainsString('1 kandidat gap dibuang', json_encode($comparison->quality_notes));
    }

    public function test_store_validates_paper_count_and_analysis_status(): void
    {
        $ctx = $this->workspaceWithAnalysedPapers();

        // Only one paper: below the minimum of 2.
        $this->actingAs($ctx['user'])
            ->from(route('projects.comparisons.index', $ctx['project']->id))
            ->post(route('projects.comparisons.store', $ctx['project']->id), [
                'saved_paper_ids' => [$ctx['saved'][0]->id],
            ])
            ->assertSessionHasErrors('saved_paper_ids');

        // A paper without a finished analysis cannot be compared.
        $paper = Paper::factory()->create(['title' => 'Paper Tanpa Analisis']);
        $unanalysed = SavedPaper::factory()
            ->for($ctx['project'], 'project')
            ->for($paper, 'paper')
            ->create();

        $this->actingAs($ctx['user'])
            ->from(route('projects.comparisons.index', $ctx['project']->id))
            ->post(route('projects.comparisons.store', $ctx['project']->id), [
                'saved_paper_ids' => [$ctx['saved'][0]->id, $unanalysed->id],
            ])
            ->assertSessionHasErrors('saved_paper_ids');

        $this->assertSame(0, ResearchComparison::count());
    }

    public function test_llm_unavailable_marks_comparison_failed(): void
    {
        $ctx = $this->workspaceWithAnalysedPapers();
        $this->bindFake([FakeLlmClient::unavailable()]);

        $this->actingAs($ctx['user'])
            ->post(route('projects.comparisons.store', $ctx['project']->id), [
                'saved_paper_ids' => [$ctx['saved'][0]->id, $ctx['saved'][1]->id],
            ]);

        $comparison = ResearchComparison::firstOrFail();
        $this->assertSame('failed', $comparison->status);
        $this->assertSame('LLM tidak tersedia, coba lagi nanti.', $comparison->error_message);
    }

    public function test_build_fails_when_fewer_than_two_analyses_exist(): void
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();
        $paper = Paper::factory()->create();
        $saved = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();

        $comparison = ResearchComparison::factory()
            ->for($project, 'project')
            ->create(['saved_paper_ids' => [$saved->id], 'status' => 'queued']);

        BuildResearchComparison::dispatch($comparison->id);

        $this->assertSame('failed', $comparison->fresh()->status);
        $this->assertStringContainsString('minimal 2 paper', $comparison->fresh()->error_message);
    }

    public function test_index_and_show_render(): void
    {
        $ctx = $this->workspaceWithAnalysedPapers();
        $this->bindFake([$this->comparisonReply()]);

        $this->actingAs($ctx['user'])
            ->post(route('projects.comparisons.store', $ctx['project']->id), [
                'saved_paper_ids' => [$ctx['saved'][0]->id, $ctx['saved'][1]->id],
            ]);

        $comparison = ResearchComparison::firstOrFail();

        $this->actingAs($ctx['user'])
            ->get(route('projects.comparisons.index', $ctx['project']->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Comparisons/Index')
                ->has('savedPapers', 2)
            );

        $this->actingAs($ctx['user'])
            ->get(route('projects.comparisons.show', [
                'project' => $ctx['project']->id,
                'comparison' => $comparison->id,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Comparisons/Show')
                ->where('comparison.status', 'done')
                ->where('comparison.summary', 'Paper pertama memakai survei daring, paper kedua memakai model bahasa. Keduanya relevan untuk tinjauan literatur.')
            );
    }

    public function test_status_endpoint_returns_pollable_json(): void
    {
        $ctx = $this->workspaceWithAnalysedPapers();
        $this->bindFake([$this->comparisonReply()]);

        $this->actingAs($ctx['user'])
            ->post(route('projects.comparisons.store', $ctx['project']->id), [
                'saved_paper_ids' => [$ctx['saved'][0]->id, $ctx['saved'][1]->id],
            ]);

        $comparison = ResearchComparison::firstOrFail();

        $this->actingAs($ctx['user'])
            ->getJson(route('projects.comparisons.status', [
                'project' => $ctx['project']->id,
                'comparison' => $comparison->id,
            ]))
            ->assertOk()
            ->assertJson(['comparison_id' => $comparison->id, 'status' => 'done']);
    }

    public function test_other_users_project_returns_404(): void
    {
        $ctx = $this->workspaceWithAnalysedPapers();
        $other = User::factory()->create();

        $this->actingAs($other)
            ->post(route('projects.comparisons.store', $ctx['project']->id), [
                'saved_paper_ids' => [$ctx['saved'][0]->id, $ctx['saved'][1]->id],
            ])
            ->assertNotFound();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $ctx = $this->workspaceWithAnalysedPapers();

        $this->get(route('projects.comparisons.index', $ctx['project']->id))
            ->assertRedirect(route('login'));
    }
}
