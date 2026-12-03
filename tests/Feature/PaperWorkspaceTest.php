<?php

namespace Tests\Feature;

use App\Models\Paper;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaperWorkspaceTest extends TestCase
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
        ]);

        Cache::store('array')->flush();
    }

    /** @return array<string, mixed> */
    private function crossrefArticleBody(): array
    {
        return ['message' => [
            'DOI' => '10.1000/abc.123',
            'title' => ['Automated Literature Review with Language Models'],
            'author' => [['given' => 'Siti', 'family' => 'Aminah'], ['given' => 'Budi', 'family' => 'Santoso']],
            'issued' => ['date-parts' => [[2024, 5, 1]]],
            'type' => 'journal-article',
            'container-title' => ['Journal of Research Automation'],
            'publisher' => 'Example Publisher',
            'URL' => 'https://doi.org/10.1000/abc.123',
            'link' => [['URL' => 'https://example.org/paper.pdf', 'content-type' => 'application/pdf']],
        ]];
    }

    private function fakeCrossrefArticle(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response($this->crossrefArticleBody()),
        ]);
    }

    public function test_save_paper_from_search_result_stores_real_provider_metadata(): void
    {
        $this->fakeCrossrefArticle();

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $response = $this->actingAs($user)->postJson(route('projects.papers.store', $project->id), [
            'provider' => 'crossref',
            'provider_id' => '10.1000/abc.123',
        ]);

        $response->assertCreated()
            ->assertJsonPath('already_saved', false)
            ->assertJsonPath('paper.doi', '10.1000/abc.123')
            ->assertJsonPath('paper.title', 'Automated Literature Review with Language Models')
            ->assertJsonPath('paper.pdf_status', 'available');

        $this->assertDatabaseCount('papers', 1);
        $this->assertDatabaseCount('saved_papers', 1);
        $this->assertDatabaseHas('papers', [
            'doi' => '10.1000/abc.123',
            'year' => 2024,
            'publisher' => 'Example Publisher',
            'pdf_url' => 'https://example.org/paper.pdf',
        ]);
    }

    public function test_saving_the_same_paper_twice_is_idempotent(): void
    {
        $this->fakeCrossrefArticle();

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();
        $payload = ['provider' => 'crossref', 'provider_id' => '10.1000/abc.123'];

        $this->actingAs($user)->postJson(route('projects.papers.store', $project->id), $payload)->assertCreated();

        $second = $this->actingAs($user)->postJson(route('projects.papers.store', $project->id), $payload);

        $second->assertOk()->assertJsonPath('already_saved', true);
        $this->assertDatabaseCount('papers', 1);
        $this->assertDatabaseCount('saved_papers', 1);
    }

    public function test_save_unknown_article_returns_not_found_and_saves_nothing(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response(['message' => 'not found'], 404),
        ]);

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $this->actingAs($user)->postJson(route('projects.papers.store', $project->id), [
            'provider' => 'crossref',
            'provider_id' => '10.1000/nope.000',
        ])->assertNotFound();

        $this->assertDatabaseCount('papers', 0);
        $this->assertDatabaseCount('saved_papers', 0);
    }

    public function test_save_rate_limited_provider_returns_429(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response(['error' => 'Rate limit exceeded'], 429),
        ]);

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $this->actingAs($user)->postJson(route('projects.papers.store', $project->id), [
            'provider' => 'crossref',
            'provider_id' => '10.1000/abc.123',
        ])->assertStatus(429)->assertJsonPath('rate_limited', true);

        $this->assertDatabaseCount('papers', 0);
    }

    public function test_saved_papers_list_renders_for_owner(): void
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();
        $paper = Paper::factory()->create(['title' => 'Saved Study on Graphs']);
        SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();

        $this->actingAs($user)
            ->get(route('projects.papers.index', $project->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Projects/SavedPapers/Index')
                ->where('project.id', $project->id)
                ->has('savedPapers.data', 1));
    }

    public function test_saved_papers_list_for_other_users_project_is_not_found(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = ResearchProject::factory()->for($owner)->create();

        $this->actingAs($intruder)
            ->get(route('projects.papers.index', $project->id))
            ->assertNotFound();

        $this->actingAs($intruder)
            ->postJson(route('projects.papers.store', $project->id), [
                'provider' => 'crossref',
                'provider_id' => '10.1000/abc.123',
            ])
            ->assertNotFound();
    }

    public function test_saved_paper_detail_shows_validation(): void
    {
        $this->fakeCrossrefArticle();

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();
        $paper = Paper::factory()->create([
            'doi' => '10.1000/abc.123',
            'title' => 'Automated Literature Review with Language Models',
            'authors' => ['Siti Aminah', 'Budi Santoso'],
            'year' => 2024,
            'publisher' => 'Example Publisher',
            'source' => 'Journal of Research Automation',
        ]);
        $saved = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();

        $this->actingAs($user)
            ->get(route('projects.papers.show', ['project' => $project->id, 'savedPaper' => $saved->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Projects/SavedPapers/Show')
                ->where('paper.doi', '10.1000/abc.123')
                ->where('validation.status', 'verified')
                ->where('validation.source', 'crossref'));
    }

    public function test_update_notes(): void
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();
        $saved = SavedPaper::factory()->for($project, 'project')->create(['notes' => null]);

        $this->actingAs($user)
            ->patch(route('projects.papers.update', ['project' => $project->id, 'savedPaper' => $saved->id]), [
                'notes' => 'Relevan untuk bab 2.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('saved_papers', [
            'id' => $saved->id,
            'notes' => 'Relevan untuk bab 2.',
        ]);
    }

    public function test_delete_removes_saved_row_but_keeps_paper(): void
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();
        $paper = Paper::factory()->create();
        $saved = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();

        $this->actingAs($user)
            ->delete(route('projects.papers.destroy', ['project' => $project->id, 'savedPaper' => $saved->id]))
            ->assertRedirect();

        $this->assertDatabaseCount('saved_papers', 0);
        $this->assertDatabaseCount('papers', 1);
    }

    public function test_saved_paper_detail_for_other_users_project_is_not_found(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = ResearchProject::factory()->for($owner)->create();
        $saved = SavedPaper::factory()->for($project, 'project')->create();

        $this->actingAs($intruder)
            ->get(route('projects.papers.show', ['project' => $project->id, 'savedPaper' => $saved->id]))
            ->assertNotFound();

        $this->actingAs($intruder)
            ->delete(route('projects.papers.destroy', ['project' => $project->id, 'savedPaper' => $saved->id]))
            ->assertNotFound();
    }

    public function test_save_paper_with_long_title_succeeds(): void
    {
        // Regresi Fase 6: title_key sepanjang 64 karakter membuat save
        // gagal (SQLSTATE 22001) untuk judul panjang yang nyata, mis.
        // "Temperature mapping of operating nanoscale devices by
        // scanning probe thermometry" (title_key 74 karakter).
        $body = $this->crossrefArticleBody();
        $body['message']['DOI'] = '10.1038/ncomms10874';
        $body['message']['title'] = ['Temperature mapping of operating nanoscale devices by scanning probe thermometry'];
        Http::fake(['api.crossref.org/*' => Http::response($body)]);

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $response = $this->actingAs($user)->postJson(route('projects.papers.store', $project->id), [
            'provider' => 'crossref',
            'provider_id' => '10.1038/ncomms10874',
        ]);

        $response->assertCreated()->assertJsonPath('already_saved', false);
        $this->assertDatabaseHas('papers', [
            'doi' => '10.1038/ncomms10874',
            'title_key' => 'temperaturemappingofoperatingnanoscaledevicesbyscanningprobethermometry',
        ]);
    }

    public function test_guests_are_redirected_from_saved_papers(): void
    {
        $project = ResearchProject::factory()->create();

        $this->get(route('projects.papers.index', $project->id))->assertRedirect(route('login'));
    }
}
