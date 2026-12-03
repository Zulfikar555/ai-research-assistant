<?php

namespace Tests\Feature;

use App\Models\Paper;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Mendeley on a deployment without the helper script (hosted): the
 * endpoints report "not_configured" (503) instead of crashing, and the
 * status endpoint says so plainly. No live Mendeley call is made.
 */
class MendeleyNotConfiguredTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{user: User, project: ResearchProject, paper: Paper, saved: SavedPaper} */
    private function workspaceWithPaper(): array
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create(['title' => 'Riset Kopi']);

        $paper = Paper::factory()->create([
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
        ]);

        $saved = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();

        return ['user' => $user, 'project' => $project, 'paper' => $paper, 'saved' => $saved];
    }

    private function withoutHelper(): void
    {
        config()->set('mendeley.helper_path', '/definitely/not/here.py');
    }

    public function test_status_endpoint_reports_not_configured(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->withoutHelper();

        $response = $this->actingAs($ctx['user'])->getJson(route('mendeley.status'));

        $response->assertOk();
        $response->assertJsonPath('status', 'not_configured');
        $response->assertJsonPath('last_error', fn ($error) => str_contains((string) $error, 'tidak dikonfigurasi'));
        $this->assertDatabaseCount('mendeley_connections', 0);
    }

    public function test_save_endpoint_returns_503_not_configured(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->withoutHelper();

        $response = $this->actingAs($ctx['user'])->postJson(route('projects.papers.mendeley.store', [
            'project' => $ctx['project']->id,
            'savedPaper' => $ctx['saved']->id,
        ]));

        $response->assertStatus(503);
        $response->assertJsonPath('status', 'not_configured');
    }

    public function test_import_endpoint_returns_503_not_configured(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->withoutHelper();

        $response = $this->actingAs($ctx['user'])->postJson(route('projects.mendeley.import.store', [
            'project' => $ctx['project']->id,
        ]));

        $response->assertStatus(503);
        $response->assertJsonPath('status', 'not_configured');
    }
}
