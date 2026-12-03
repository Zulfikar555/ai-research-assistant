<?php

namespace Tests\Unit;

use App\Jobs\SaveToMendeley;
use App\Jobs\UploadPdfToMendeley;
use App\Models\MendeleyConnection;
use App\Models\MendeleySyncLog;
use App\Models\Paper;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use App\Services\Mendeley\MendeleyResult;
use App\Services\Mendeley\MendeleyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeMendeleyClient;
use Tests\TestCase;

/**
 * Step 4 (Fase 11): SaveToMendeley chains UploadPdfToMendeley after
 * the metadata save succeeds — and only then.
 */
class SaveToMendeleyTest extends TestCase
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
            'open_access' => true,
            'pdf_url' => 'https://example.org/paper.pdf',
        ]);

        $saved = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();

        return ['user' => $user, 'project' => $project, 'paper' => $paper, 'saved' => $saved];
    }

    private function connect(User $user): MendeleyConnection
    {
        return MendeleyConnection::factory()->for($user)->create(['status' => 'connected']);
    }

    public function test_chains_pdf_upload_after_successful_save(): void
    {
        Queue::fake();

        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $service = new MendeleyService(new FakeMendeleyClient());

        (new SaveToMendeley($ctx['saved']->id))->handle($service);

        $this->assertSame('mendeley-doc-1', $ctx['saved']->fresh()->mendeley_document_id);
        Queue::assertPushed(UploadPdfToMendeley::class, fn ($job) => $job->savedPaperId === $ctx['saved']->id);
    }

    public function test_chains_pdf_upload_on_already_saved_row(): void
    {
        Queue::fake();

        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $ctx['saved']->update(['mendeley_document_id' => 'mendeley-doc-9']);
        $service = new MendeleyService(new FakeMendeleyClient());

        (new SaveToMendeley($ctx['saved']->id))->handle($service);

        Queue::assertPushed(UploadPdfToMendeley::class, fn ($job) => $job->savedPaperId === $ctx['saved']->id);

        $log = MendeleySyncLog::where('direction', 'export')->firstOrFail();
        $this->assertSame('done', $log->status);
    }

    public function test_does_not_chain_upload_when_metadata_save_fails(): void
    {
        Queue::fake();

        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $service = new MendeleyService(new FakeMendeleyClient(
            addError: MendeleyResult::failure(403, 'Mendeley menolak permintaan ini.')
        ));

        (new SaveToMendeley($ctx['saved']->id))->handle($service);

        $this->assertNull($ctx['saved']->fresh()->mendeley_document_id);
        Queue::assertNotPushed(UploadPdfToMendeley::class);
    }

    public function test_does_not_chain_upload_when_rate_limited(): void
    {
        Queue::fake();

        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $service = new MendeleyService(new FakeMendeleyClient(
            addError: MendeleyResult::failure(429, 'Batas laju.', rateLimited: true)
        ));

        (new SaveToMendeley($ctx['saved']->id))->handle($service);

        $this->assertNull($ctx['saved']->fresh()->mendeley_document_id);
        Queue::assertNotPushed(UploadPdfToMendeley::class);

        // The 'running' export log is the controller's job (it starts
        // it before dispatching); the job alone writes no log on the
        // rate-limited path.
        $this->assertSame(0, MendeleySyncLog::where('direction', 'export')->count());
    }
}
