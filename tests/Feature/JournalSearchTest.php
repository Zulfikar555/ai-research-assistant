<?php

namespace Tests\Feature;

use App\Models\ResearchProject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class JournalSearchTest extends TestCase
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

    private function openAlexBody(): array
    {
        return [
            'results' => [
                [
                    'id' => 'https://openalex.org/W1234567890',
                    'doi' => 'https://doi.org/10.1000/ABC.123',
                    'title' => 'Automated Literature Review with Language Models',
                    'publication_year' => 2024,
                    'type' => 'article',
                    'authorships' => [
                        ['author' => ['display_name' => 'Siti Aminah']],
                        ['author' => ['display_name' => 'Budi Santoso']],
                    ],
                    'primary_location' => [
                        'source' => ['display_name' => 'Journal of Research Automation'],
                        'landing_page_url' => 'https://example.org/landing',
                    ],
                    'best_oa_location' => ['pdf_url' => 'https://example.org/paper.pdf'],
                    'abstract_inverted_index' => [
                        'We' => [0],
                        'review' => [1],
                        'papers.' => [2],
                    ],
                ],
            ],
        ];
    }

    private function crossrefBody(): array
    {
        return [
            'message' => [
                'items' => [
                    [
                        'DOI' => '10.1000/abc.123',
                        'title' => ['Automated Literature Review with Language Models'],
                        'author' => [['given' => 'Siti', 'family' => 'Aminah']],
                        'issued' => ['date-parts' => [[2024, 5, 1]]],
                        'type' => 'journal-article',
                        'container-title' => ['Journal of Research Automation'],
                        'publisher' => 'Example Publisher',
                        'URL' => 'https://doi.org/10.1000/abc.123',
                    ],
                    [
                        'DOI' => '10.1000/other.999',
                        'title' => ['A Different Study on Citation Graphs'],
                        'author' => [['given' => 'Rina', 'family' => 'Wijaya']],
                        'issued' => ['date-parts' => [[2019, 1, 1]]],
                        'type' => 'journal-article',
                        'container-title' => ['Graph Journal'],
                        'publisher' => 'Graph Press',
                        'URL' => 'https://doi.org/10.1000/other.999',
                    ],
                ],
            ],
        ];
    }

    public function test_guests_are_redirected_from_search_page(): void
    {
        $project = ResearchProject::factory()->create();

        $this->get(route('projects.search', $project->id))->assertRedirect(route('login'));
    }

    public function test_search_page_renders_for_owner(): void
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $this->actingAs($user)
            ->get(route('projects.search', $project->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Projects/Search')
                ->where('project.id', $project->id)
                ->where('search', null)
                ->has('providers', 3));
    }

    public function test_other_users_cannot_open_search_page(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = ResearchProject::factory()->for($owner)->create();

        $this->actingAs($intruder)
            ->get(route('projects.search', $project->id))
            ->assertNotFound();
    }

    public function test_search_requires_a_query(): void
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $this->actingAs($user)
            ->postJson(route('projects.search.store', $project->id), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('query');
    }

    public function test_search_records_run_and_returns_queued_response(): void
    {
        Http::fake([
            'api.openalex.org/*' => Http::response($this->openAlexBody()),
            'api.crossref.org/*' => Http::response($this->crossrefBody()),
            'api.semanticscholar.org/*' => Http::response(['total' => 0, 'data' => []]),
        ]);

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $response = $this->actingAs($user)->postJson(route('projects.search.store', $project->id), [
            'query' => 'literature review automation',
            'sources' => ['openalex', 'crossref'],
        ]);

        $response->assertStatus(202)->assertJsonStructure(['search_id', 'status', 'results_url', 'status_url']);

        $searchId = $response->json('search_id');

        $status = $this->actingAs($user)
            ->getJson(route('projects.search.status', ['project' => $project->id, 'searchId' => $searchId]));

        $status->assertOk()->assertJsonPath('status', 'completed');
        $this->assertGreaterThanOrEqual(2, $status->json('total'));
        $this->assertArrayHasKey('openalex', $status->json('providers'));
    }

    public function test_results_are_deduplicated_by_doi_across_providers(): void
    {
        Http::fake([
            'api.openalex.org/*' => Http::response($this->openAlexBody()),
            'api.crossref.org/*' => Http::response($this->crossrefBody()),
        ]);

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $response = $this->actingAs($user)->postJson(route('projects.search.store', $project->id), [
            'query' => 'literature review',
            'sources' => ['openalex', 'crossref'],
        ]);

        $run = $this->actingAs($user)->getJson(route('projects.search.status', [
            'project' => $project->id,
            'searchId' => $response->json('search_id'),
        ]))->json();

        $titles = array_column($run['results'], 'title');
        $this->assertCount(2, $run['results'], 'DOI duplicate should be merged, distinct DOI kept');
        $this->assertSame(1, count(array_filter($titles, fn ($title) => str_contains($title, 'Automated Literature'))));

        $merged = collect($run['results'])->firstWhere('doi', '10.1000/abc.123');
        $this->assertNotEmpty($merged);
        $this->assertCount(2, $merged['sources']);
        $this->assertSame('available', $merged['pdf_status']);
    }

    public function test_year_filter_is_applied_to_results(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response($this->crossrefBody()),
        ]);

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $response = $this->actingAs($user)->postJson(route('projects.search.store', $project->id), [
            'query' => 'citations',
            'year_from' => 2020,
            'sources' => ['crossref'],
        ]);

        $run = $this->actingAs($user)->getJson(route('projects.search.status', [
            'project' => $project->id,
            'searchId' => $response->json('search_id'),
        ]))->json();

        $this->assertSame(1, $run['total']);
        $this->assertSame(2024, $run['results'][0]['year']);
    }

    public function test_rate_limited_provider_is_reported_not_failed(): void
    {
        Http::fake([
            'api.openalex.org/*' => Http::response(['error' => 'Rate limit exceeded'], 429),
            'api.crossref.org/*' => Http::response($this->crossrefBody()),
            'api.semanticscholar.org/*' => Http::response(['data' => []]),
        ]);

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $response = $this->actingAs($user)->postJson(route('projects.search.store', $project->id), [
            'query' => 'citations',
            'sources' => ['openalex', 'crossref'],
        ]);

        $run = $this->actingAs($user)->getJson(route('projects.search.status', [
            'project' => $project->id,
            'searchId' => $response->json('search_id'),
        ]))->json();

        $this->assertSame('completed', $run['status']);
        $this->assertSame('rate_limited', $run['providers']['openalex']['status']);
        $this->assertArrayHasKey('openalex', $run['errors']);
        $this->assertStringContainsString('429', $run['errors']['openalex']);
        $this->assertSame('ok', $run['providers']['crossref']['status']);
        $this->assertGreaterThan(0, $run['total']);
    }

    public function test_article_detail_uses_live_provider_metadata(): void
    {
        Http::fake([
            'api.openalex.org/works/W1234567890*' => Http::response($this->openAlexBody()['results'][0]),
        ]);

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $this->actingAs($user)
            ->get(route('projects.articles.show', [
                'project' => $project->id,
                'provider' => 'openalex',
                'id' => 'W1234567890',
            ]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Projects/Article')
                ->where('paper.title', 'Automated Literature Review with Language Models')
                ->where('paper.doi', '10.1000/abc.123')
                ->where('paper.year', 2024)
                ->where('error', null));
    }

    public function test_article_detail_reports_missing_record_without_inventing_metadata(): void
    {
        Http::fake([
            'api.openalex.org/*' => Http::response(['error' => 'not found'], 404),
        ]);

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $response = $this->actingAs($user)->get(route('projects.articles.show', [
            'project' => $project->id,
            'provider' => 'openalex',
            'id' => 'W0000000000',
        ]));

        $response->assertOk()->assertInertia(fn ($page) => $page
            ->component('Projects/Article')
            ->where('paper', null)
            ->where('error', fn ($error) => is_string($error) && $error !== ''));
    }

    public function test_article_detail_for_other_users_project_is_not_found(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = ResearchProject::factory()->for($owner)->create();

        $this->actingAs($intruder)
            ->get(route('projects.articles.show', [
                'project' => $project->id,
                'provider' => 'crossref',
                'id' => '10.1000/abc.123',
            ]))
            ->assertNotFound();
    }

    public function test_unknown_search_id_returns_not_found(): void
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $this->actingAs($user)
            ->getJson(route('projects.search.status', [
                'project' => $project->id,
                'searchId' => '00000000-0000-4000-8000-000000000000',
            ]))
            ->assertNotFound();
    }
}
