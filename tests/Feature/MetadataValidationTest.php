<?php

namespace Tests\Feature;

use App\Models\ResearchProject;
use App\Models\User;
use App\Services\AcademicSearch\MetadataValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MetadataValidationTest extends TestCase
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
    private function crossrefArticleBody(array $overrides = []): array
    {
        return ['message' => array_merge([
            'DOI' => '10.1000/abc.123',
            'title' => ['Automated Literature Review with Language Models'],
            'author' => [['given' => 'Siti', 'family' => 'Aminah'], ['given' => 'Budi', 'family' => 'Santoso']],
            'issued' => ['date-parts' => [[2024, 5, 1]]],
            'type' => 'journal-article',
            'container-title' => ['Journal of Research Automation'],
            'publisher' => 'Example Publisher',
            'URL' => 'https://doi.org/10.1000/abc.123',
        ], $overrides)];
    }

    /** @return array<string, mixed> */
    private function claimedPaper(array $overrides = []): array
    {
        return array_merge([
            'provider' => 'openalex',
            'provider_id' => 'W1234567890',
            'title' => 'Automated Literature Review with Language Models',
            'authors' => ['Siti Aminah', 'Budi Santoso'],
            'year' => 2024,
            'doi' => '10.1000/abc.123',
            'type' => 'article',
            'source' => 'Journal of Research Automation',
            'publisher' => 'Journal of Research Automation',
            'abstract' => 'We review papers.',
            'url' => 'https://example.org/landing',
            'pdf_url' => 'https://example.org/paper.pdf',
            'pdf_status' => 'available',
            'open_access' => true,
        ], $overrides);
    }

    public function test_validation_returns_verified_when_crossref_matches(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response($this->crossrefArticleBody()),
        ]);

        $validation = app(MetadataValidator::class)->validate($this->claimedPaper());

        $this->assertSame('verified', $validation['status']);
        $this->assertSame('crossref', $validation['source']);
        $this->assertFalse($validation['rate_limited']);
        $this->assertSame('match', $validation['fields']['doi']['status']);
        $this->assertSame('match', $validation['fields']['title']['status']);
        $this->assertSame('match', $validation['fields']['authors']['status']);
        $this->assertSame('match', $validation['fields']['year']['status']);
        $this->assertSame('match', $validation['fields']['publisher']['status']);
    }

    public function test_validation_returns_partial_when_a_field_cannot_be_checked(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response($this->crossrefArticleBody()),
        ]);

        $validation = app(MetadataValidator::class)->validate(
            $this->claimedPaper(['publisher' => null, 'source' => null])
        );

        $this->assertSame('partial', $validation['status']);
        $this->assertSame('unverifiable', $validation['fields']['publisher']['status']);
        $this->assertSame('match', $validation['fields']['doi']['status']);
    }

    public function test_validation_returns_unverified_when_a_field_mismatches(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response($this->crossrefArticleBody()),
        ]);

        $validation = app(MetadataValidator::class)->validate($this->claimedPaper(['year' => 2023]));

        $this->assertSame('unverified', $validation['status']);
        $this->assertSame('mismatch', $validation['fields']['year']['status']);
        $this->assertSame(2023, $validation['fields']['year']['claimed']);
        $this->assertSame(2024, $validation['fields']['year']['authoritative']);
    }

    public function test_validation_returns_unverified_when_doi_is_not_found_anywhere(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response(['message' => 'not found'], 404),
            'api.openalex.org/*' => Http::response(['error' => 'not found'], 404),
        ]);

        $validation = app(MetadataValidator::class)->validate($this->claimedPaper());

        $this->assertSame('unverified', $validation['status']);
        $this->assertNull($validation['source']);
        $this->assertNotEmpty($validation['error']);
        $this->assertSame('unverifiable', $validation['fields']['doi']['status']);
    }

    public function test_validation_reports_rate_limit_instead_of_failing(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response(['error' => 'Rate limit exceeded'], 429),
        ]);

        $validation = app(MetadataValidator::class)->validate($this->claimedPaper());

        $this->assertSame('unverified', $validation['status']);
        $this->assertTrue($validation['rate_limited']);
        $this->assertStringContainsString('429', $validation['error'] ?? '');
    }

    public function test_validation_falls_back_to_openalex_when_crossref_has_no_record(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response(['message' => 'not found'], 404),
            'api.openalex.org/*' => Http::response([
                'id' => 'https://openalex.org/W1234567890',
                'doi' => 'https://doi.org/10.1000/abc.123',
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
                'open_access' => ['is_oa' => true],
            ]),
        ]);

        $validation = app(MetadataValidator::class)->validate($this->claimedPaper());

        $this->assertSame('verified', $validation['status']);
        $this->assertSame('openalex', $validation['source']);
    }

    public function test_validation_uses_title_lookup_for_papers_without_doi(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response(['message' => ['items' => [
                $this->crossrefArticleBody()['message'],
            ]]]),
        ]);

        $validation = app(MetadataValidator::class)->validate(
            $this->claimedPaper(['doi' => null, 'publisher' => 'Example Publisher'])
        );

        // No DOI to check, so the best honest verdict is partial.
        $this->assertSame('partial', $validation['status']);
        $this->assertSame('crossref', $validation['source']);
        $this->assertSame('match', $validation['fields']['title']['status']);
        $this->assertSame('unverifiable', $validation['fields']['doi']['status']);
    }

    public function test_validation_result_is_cached(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response($this->crossrefArticleBody()),
        ]);

        $validator = app(MetadataValidator::class);

        $first = $validator->validate($this->claimedPaper());
        $second = $validator->validate($this->claimedPaper());

        $this->assertFalse($first['cached']);
        $this->assertTrue($second['cached']);
        $this->assertSame($first['status'], $second['status']);
    }

    public function test_validate_endpoint_returns_verification_json(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response($this->crossrefArticleBody()),
        ]);

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $this->actingAs($user)
            ->getJson(route('projects.articles.validate', [
                'project' => $project->id,
                'provider' => 'crossref',
                'id' => '10.1000/abc.123',
            ]))
            ->assertOk()
            ->assertJsonPath('validation.status', 'verified')
            ->assertJsonPath('validation.source', 'crossref')
            ->assertJsonPath('paper.doi', '10.1000/abc.123')
            ->assertJsonPath('paper.title', 'Automated Literature Review with Language Models');
    }

    public function test_validate_endpoint_reports_rate_limit_as_flag_not_error_page(): void
    {
        Http::fake([
            'api.crossref.org/*' => Http::response(['error' => 'Rate limit exceeded'], 429),
        ]);

        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create();

        $this->actingAs($user)
            ->getJson(route('projects.articles.validate', [
                'project' => $project->id,
                'provider' => 'crossref',
                'id' => '10.1000/abc.123',
            ]))
            ->assertOk()
            ->assertJsonPath('validation.rate_limited', true)
            ->assertJsonPath('validation.status', 'unverified')
            ->assertJsonPath('paper', null);
    }

    public function test_validate_endpoint_for_other_users_project_is_not_found(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $project = ResearchProject::factory()->for($owner)->create();

        $this->actingAs($intruder)
            ->getJson(route('projects.articles.validate', [
                'project' => $project->id,
                'provider' => 'crossref',
                'id' => '10.1000/abc.123',
            ]))
            ->assertNotFound();
    }
}
