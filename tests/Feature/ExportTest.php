<?php

namespace Tests\Feature;

use App\Models\Paper;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ExportTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{user: User, project: ResearchProject, paper: Paper, saved: SavedPaper} */
    private function workspaceWithPaper(array $overrides = []): array
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create(['title' => 'Riset Kopi']);

        $paper = Paper::factory()->create(array_merge([
            'doi' => '10.1000/abc.123',
            'title' => 'Automated Literature Review with Language Models',
            'title_key' => 'automatedliteraturereviewwithlanguagemodels',
            'authors' => ['Siti Aminah', 'Budi Santoso'],
            'year' => 2024,
            'publisher' => 'Example Publisher',
            'source' => 'Journal of Research Automation',
            'abstract' => 'Ringkasan contoh tentang tinjauan literatur otomatis.',
            'pdf_url' => 'https://example.org/paper.pdf',
            'pdf_status' => 'available',
        ], $overrides));

        $saved = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();

        return ['user' => $user, 'project' => $project, 'paper' => $paper, 'saved' => $saved];
    }

    public function test_download_all_ris_contains_correct_tags(): void
    {
        $ctx = $this->workspaceWithPaper();

        $response = $this->actingAs($ctx['user'])
            ->get(route('projects.exports.download', ['project' => $ctx['project']->id, 'format' => 'ris']));

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/x-research-info-systems')
            ->assertHeader('Content-Disposition', 'attachment; filename="project-riset-kopi-references.ris"');

        $body = $response->getContent();
        $this->assertStringContainsString('TY  - JOUR', $body);
        $this->assertStringContainsString('AU  - Aminah, Siti', $body);
        $this->assertStringContainsString('AU  - Santoso, Budi', $body);
        $this->assertStringContainsString('TI  - Automated Literature Review with Language Models', $body);
        $this->assertStringContainsString('JO  - Journal of Research Automation', $body);
        $this->assertStringContainsString('PY  - 2024', $body);
        $this->assertStringContainsString('DO  - 10.1000/abc.123', $body);
        $this->assertStringContainsString('UR  - https://doi.org/10.1000/abc.123', $body);
        $this->assertStringContainsString('AB  - Ringkasan contoh tentang tinjauan literatur otomatis.', $body);
        $this->assertStringContainsString('ER  - ', $body);
    }

    public function test_download_all_bibtex_contains_correct_entry(): void
    {
        $ctx = $this->workspaceWithPaper();

        $response = $this->actingAs($ctx['user'])
            ->get(route('projects.exports.download', ['project' => $ctx['project']->id, 'format' => 'bibtex']));

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/x-bibtex')
            ->assertHeader('Content-Disposition', 'attachment; filename="project-riset-kopi-references.bib"');

        $body = $response->getContent();
        $this->assertStringContainsString('@article{aminah2024automated,', $body);
        $this->assertStringContainsString('author = {Siti Aminah and Budi Santoso},', $body);
        $this->assertStringContainsString('title = {Automated Literature Review with Language Models},', $body);
        $this->assertStringContainsString('journal = {Journal of Research Automation},', $body);
        $this->assertStringContainsString('year = {2024},', $body);
        $this->assertStringContainsString('doi = {10.1000/abc.123},', $body);
        $this->assertStringContainsString('url = {https://doi.org/10.1000/abc.123},', $body);
        $this->assertStringContainsString('abstract = {Ringkasan contoh tentang tinjauan literatur otomatis.},', $body);
    }

    public function test_bibtex_keys_are_unique_for_same_author_and_year(): void
    {
        $ctx = $this->workspaceWithPaper();

        $second = Paper::factory()->create([
            'doi' => '10.1000/xyz.999',
            'title' => 'Automated Screening of Clinical Trials',
            'title_key' => 'automatedscreeningofclinicaltrials',
            'authors' => ['Siti Aminah'],
            'year' => 2024,
        ]);
        SavedPaper::factory()->for($ctx['project'], 'project')->for($second, 'paper')->create();

        $body = $this->actingAs($ctx['user'])
            ->get(route('projects.exports.download', ['project' => $ctx['project']->id, 'format' => 'bibtex']))
            ->getContent();

        $this->assertStringContainsString('@article{aminah2024automated,', $body);
        $this->assertStringContainsString('@article{aminah2024automateda,', $body);
    }

    public function test_missing_fields_are_skipped_not_invented(): void
    {
        $ctx = $this->workspaceWithPaper([
            'doi' => null,
            'authors' => [],
            'year' => null,
            'publisher' => null,
            'source' => null,
            'abstract' => null,
            'pdf_url' => null,
            'pdf_status' => 'unavailable',
        ]);

        $ris = $this->actingAs($ctx['user'])
            ->get(route('projects.exports.download', ['project' => $ctx['project']->id, 'format' => 'ris']))
            ->getContent();

        $this->assertStringContainsString('TY  - JOUR', $ris);
        $this->assertStringContainsString('TI  - Automated Literature Review with Language Models', $ris);
        $this->assertStringNotContainsString('AU  - ', $ris);
        $this->assertStringNotContainsString('PY  - ', $ris);
        $this->assertStringNotContainsString('DO  - ', $ris);
        $this->assertStringNotContainsString('UR  - ', $ris);
        $this->assertStringNotContainsString('AB  - ', $ris);

        $bibtex = $this->actingAs($ctx['user'])
            ->get(route('projects.exports.download', ['project' => $ctx['project']->id, 'format' => 'bibtex']))
            ->getContent();

        $this->assertStringContainsString('@article{papernodateautomated,', $bibtex);
        $this->assertStringContainsString('title = {Automated Literature Review with Language Models},', $bibtex);
        $this->assertStringNotContainsString('author = ', $bibtex);
        $this->assertStringNotContainsString('year = ', $bibtex);
        $this->assertStringNotContainsString('doi = ', $bibtex);
        $this->assertStringNotContainsString('abstract = ', $bibtex);
    }

    public function test_export_records_history_and_shows_it_on_index(): void
    {
        $ctx = $this->workspaceWithPaper();

        $this->actingAs($ctx['user'])
            ->get(route('projects.exports.download', ['project' => $ctx['project']->id, 'format' => 'ris']))
            ->assertOk();

        $this->assertDatabaseHas('export_histories', [
            'project_id' => $ctx['project']->id,
            'format' => 'ris',
            'paper_count' => 1,
        ]);

        $this->actingAs($ctx['user'])
            ->get(route('projects.papers.index', $ctx['project']->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('exportHistories', 1)
                ->where('exportHistories.0.format', 'ris')
                ->where('exportHistories.0.paper_count', 1)
            );
    }

    public function test_empty_project_export_returns_valid_empty_file(): void
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create(['title' => 'Proyek Kosong']);

        $response = $this->actingAs($user)
            ->get(route('projects.exports.download', ['project' => $project->id, 'format' => 'ris']));

        $response->assertOk();
        $this->assertSame('', $response->getContent());

        $this->assertDatabaseHas('export_histories', [
            'project_id' => $project->id,
            'format' => 'ris',
            'paper_count' => 0,
        ]);
    }

    public function test_single_paper_export_contains_only_that_paper(): void
    {
        $ctx = $this->workspaceWithPaper();

        $other = Paper::factory()->create([
            'doi' => '10.1000/xyz.999',
            'title' => 'Judul Lain yang Tidak Diekspor',
            'title_key' => 'judullainyangtidakdiekspor',
            'authors' => ['Dewi Lestari'],
            'year' => 2023,
        ]);
        SavedPaper::factory()->for($ctx['project'], 'project')->for($other, 'paper')->create();

        $response = $this->actingAs($ctx['user'])
            ->get(route('projects.papers.exports.download', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
                'format' => 'bibtex',
            ]));

        $response->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="automated-literature-review-with-language-models.bib"');

        $body = $response->getContent();
        $this->assertStringContainsString('Automated Literature Review with Language Models', $body);
        $this->assertStringNotContainsString('Judul Lain yang Tidak Diekspor', $body);

        $this->assertDatabaseHas('export_histories', [
            'project_id' => $ctx['project']->id,
            'format' => 'bibtex',
            'paper_count' => 1,
        ]);
    }

    public function test_other_users_project_returns_404(): void
    {
        $ctx = $this->workspaceWithPaper();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->get(route('projects.exports.download', ['project' => $ctx['project']->id, 'format' => 'ris']))
            ->assertNotFound();

        $this->actingAs($stranger)
            ->get(route('projects.papers.exports.download', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
                'format' => 'ris',
            ]))
            ->assertNotFound();
    }

    public function test_saved_paper_from_another_project_returns_404(): void
    {
        $ctx = $this->workspaceWithPaper();
        $otherProject = ResearchProject::factory()->for($ctx['user'])->create();

        $this->actingAs($ctx['user'])
            ->get(route('projects.papers.exports.download', [
                'project' => $otherProject->id,
                'savedPaper' => $ctx['saved']->id,
                'format' => 'ris',
            ]))
            ->assertNotFound();
    }

    public function test_invalid_format_returns_404(): void
    {
        $ctx = $this->workspaceWithPaper();

        $this->actingAs($ctx['user'])
            ->get("/projects/{$ctx['project']->id}/exports/csv")
            ->assertNotFound();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $ctx = $this->workspaceWithPaper();

        $this->get(route('projects.exports.download', ['project' => $ctx['project']->id, 'format' => 'ris']))
            ->assertRedirect(route('login'));
    }
}
