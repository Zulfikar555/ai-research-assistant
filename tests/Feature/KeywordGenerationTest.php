<?php

namespace Tests\Feature;

use App\Jobs\GenerateKeywords;
use App\Models\KeywordSet;
use App\Models\ResearchProject;
use App\Models\User;
use App\Services\AiAnalysis\LlmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeLlmClient;
use Tests\TestCase;

class KeywordGenerationTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{user: User, project: ResearchProject} */
    private function projectContext(array $overrides = []): array
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create(array_merge([
            'title' => 'Termometri intraseluler dengan sensor fluoresen',
            'description' => 'Penelitian tentang pengukuran suhu di dalam sel hidup memakai sensor fluoresen.',
        ], $overrides));

        return ['user' => $user, 'project' => $project];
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
            'keywords_id' => [
                'termometri intraseluler',
                'sensor fluoresen',
                'pengukuran suhu sel',
                'biologi termal',
            ],
            'keywords_en' => [
                'intracellular thermometry',
                'fluorescent sensors',
                'cell temperature measurement',
                'thermal biology',
            ],
        ], JSON_UNESCAPED_UNICODE);
    }

    public function test_store_generates_and_stores_keywords(): void
    {
        $ctx = $this->projectContext();
        $this->bindFake([$this->validReply()]);

        $response = $this->actingAs($ctx['user'])
            ->postJson(route('projects.keywords.store', ['project' => $ctx['project']->id]));

        $response->assertCreated()->assertJson(['status' => 'queued']);

        $set = KeywordSet::firstOrFail();
        $this->assertSame('done', $set->status);
        $this->assertSame([
            'termometri intraseluler',
            'sensor fluoresen',
            'pengukuran suhu sel',
            'biologi termal',
        ], $set->keywords_id);
        $this->assertSame([
            'intracellular thermometry',
            'fluorescent sensors',
            'cell temperature measurement',
            'thermal biology',
        ], $set->keywords_en);
        $this->assertNull($set->error_message);
    }

    public function test_store_cleans_duplicates_and_caps_keywords(): void
    {
        $ctx = $this->projectContext();
        $this->bindFake([json_encode([
            'keywords_id' => [
                '  sensor fluoresen  ',
                'Sensor Fluoresen',
                '',
                '  ',
                123,
                str_repeat('a', 150),
                ...array_map(fn ($i) => "kata kunci {$i}", range(1, 20)),
            ],
            'keywords_en' => [],
        ], JSON_UNESCAPED_UNICODE)]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.keywords.store', ['project' => $ctx['project']->id]))
            ->assertCreated();

        $set = KeywordSet::firstOrFail();
        $this->assertSame('done', $set->status);
        // One cleaned duplicate, empties / numbers / over-long dropped,
        // capped at 12 per locale.
        $this->assertSame(12, count($set->keywords_id));
        $this->assertSame('sensor fluoresen', $set->keywords_id[0]);
        $this->assertSame('kata kunci 1', $set->keywords_id[1]);
        $this->assertNull($set->keywords_en);
    }

    public function test_empty_llm_reply_marks_set_failed(): void
    {
        $ctx = $this->projectContext();
        $this->bindFake([json_encode(['keywords_id' => [], 'keywords_en' => []], JSON_UNESCAPED_UNICODE)]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.keywords.store', ['project' => $ctx['project']->id]))
            ->assertCreated();

        $set = KeywordSet::firstOrFail();
        $this->assertSame('failed', $set->status);
        $this->assertSame('LLM tidak menghasilkan kata kunci yang dapat dipakai.', $set->error_message);
    }

    public function test_llm_unavailable_marks_set_failed_with_clear_message(): void
    {
        $ctx = $this->projectContext();
        $this->bindFake([FakeLlmClient::unavailable()]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.keywords.store', ['project' => $ctx['project']->id]))
            ->assertCreated();

        $set = KeywordSet::firstOrFail();
        $this->assertSame('failed', $set->status);
        $this->assertSame('LLM tidak tersedia, coba lagi nanti.', $set->error_message);
    }

    public function test_rate_limit_releases_job_then_retry_succeeds(): void
    {
        $ctx = $this->projectContext();
        $fake = $this->bindFake([FakeLlmClient::rateLimited(1), $this->validReply()]);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.keywords.store', ['project' => $ctx['project']->id]))
            ->assertCreated();

        // Sync driver does not re-run a released job: the set stays queued.
        $set = KeywordSet::firstOrFail();
        $this->assertSame('queued', $set->status);
        $this->assertSame(1, $fake->calls);

        GenerateKeywords::dispatch($set->id);

        $this->assertSame('done', $set->fresh()->status);
        $this->assertSame(2, $fake->calls);
    }

    public function test_store_returns_running_when_already_running(): void
    {
        $ctx = $this->projectContext();
        KeywordSet::factory()->for($ctx['project'], 'project')->create(['status' => 'queued']);

        $this->actingAs($ctx['user'])
            ->postJson(route('projects.keywords.store', ['project' => $ctx['project']->id]))
            ->assertOk()
            ->assertJson(['already_running' => true]);

        $this->assertSame(1, KeywordSet::count());
    }

    public function test_other_users_project_returns_404(): void
    {
        $ctx = $this->projectContext();
        $other = User::factory()->create();

        $this->actingAs($other)
            ->postJson(route('projects.keywords.store', ['project' => $ctx['project']->id]))
            ->assertNotFound();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $ctx = $this->projectContext();

        $this->postJson(route('projects.keywords.store', ['project' => $ctx['project']->id]))
            ->assertUnauthorized();
    }

    public function test_project_show_page_contains_latest_keyword_set(): void
    {
        $ctx = $this->projectContext();
        $set = KeywordSet::factory()->for($ctx['project'], 'project')->create();

        $this->actingAs($ctx['user'])
            ->get(route('projects.show', ['project' => $ctx['project']->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Show')
                ->where('latestKeywordSet.id', $set->id)
                ->where('latestKeywordSet.status', 'done')
                ->has('latestKeywordSet.keywords_id', 3)
                ->has('latestKeywordSet.keywords_en', 3)
            );
    }

    public function test_search_page_shows_keyword_chips_and_prefill(): void
    {
        $ctx = $this->projectContext();
        KeywordSet::factory()->for($ctx['project'], 'project')->create([
            'keywords_id' => ['termometri intraseluler', 'sensor fluoresen'],
            'keywords_en' => ['intracellular thermometry'],
        ]);

        $this->actingAs($ctx['user'])
            ->get(route('projects.search', ['project' => $ctx['project']->id, 'q' => 'termometri intraseluler']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/Search')
                ->where('initialQuery', 'termometri intraseluler')
                ->where('keywordSet.status', 'done')
                ->has('keywordSet.keywords_id', 2)
                ->has('keywordSet.keywords_en', 1)
            );
    }
}
