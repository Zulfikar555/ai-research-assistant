<?php

namespace Tests\Feature;

use App\Jobs\ImportFromMendeley;
use App\Jobs\SaveToMendeley;
use App\Jobs\UploadPdfToMendeley;
use App\Models\MendeleyConnection;
use App\Models\MendeleySyncLog;
use App\Models\Paper;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use App\Services\AiAnalysis\FullTextService;
use App\Services\Mendeley\MendeleyClientInterface;
use App\Services\Mendeley\MendeleyResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeMendeleyClient;
use Tests\Support\StubFullTextService;
use Tests\TestCase;

class MendeleyTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{user: User, project: ResearchProject, paper: Paper, saved: SavedPaper} */
    private function workspaceWithPaper(array $paperOverrides = []): array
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
            'abstract' => 'Abstrak singkat tentang penelitian ini.',
            'pdf_url' => null,
            'pdf_status' => 'unavailable',
            'open_access' => false,
        ], $paperOverrides));

        $saved = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();

        return ['user' => $user, 'project' => $project, 'paper' => $paper, 'saved' => $saved];
    }

    private function connect(User $user, array $overrides = []): MendeleyConnection
    {
        return MendeleyConnection::factory()->for($user)->create(array_merge(
            ['status' => 'connected'],
            $overrides
        ));
    }

    private function bindFake(FakeMendeleyClient $fake): FakeMendeleyClient
    {
        $this->app->instance(MendeleyClientInterface::class, $fake);

        return $fake;
    }

    private function saveUrl(array $ctx): string
    {
        return route('projects.papers.mendeley.store', [
            'project' => $ctx['project']->id,
            'savedPaper' => $ctx['saved']->id,
        ]);
    }

    private function saveStatusUrl(array $ctx): string
    {
        return route('projects.papers.mendeley.status', [
            'project' => $ctx['project']->id,
            'savedPaper' => $ctx['saved']->id,
        ]);
    }

    private function importUrl(array $ctx): string
    {
        return route('projects.mendeley.import.store', ['project' => $ctx['project']->id]);
    }

    private function importStatusUrl(array $ctx): string
    {
        return route('projects.mendeley.import.status', ['project' => $ctx['project']->id]);
    }

    public function test_dashboard_shows_mendeley_connection_section(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $fake = $this->bindFake(new FakeMendeleyClient(documents: [
            ['id' => 'm-1', 'title' => 'Satu', 'year' => 2024],
        ]));

        $this->actingAs($ctx['user'])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('mendeley.status', 'connected')
                ->where('mendeley.profile_name', 'Test User')
                ->where('mendeley.library_count', 1)
            );

        $this->assertSame(1, $fake->callsTo('profile'));
    }

    public function test_dashboard_disconnected_does_not_call_mendeley_api(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user'], ['status' => 'disconnected']);
        $fake = $this->bindFake(new FakeMendeleyClient());

        $this->actingAs($ctx['user'])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('mendeley.status', 'disconnected')
            );

        $this->assertSame(0, $fake->callsTo('profile'));
        $this->assertSame(0, $fake->callsTo('listDocuments'));
    }

    public function test_status_endpoint_returns_live_summary(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $this->bindFake(new FakeMendeleyClient());

        $this->actingAs($ctx['user'])
            ->getJson(route('mendeley.status'))
            ->assertOk()
            ->assertJson([
                'status' => 'connected',
                'profile_name' => 'Test User',
                'library_count' => 0,
            ]);
    }

    public function test_reconnect_after_disconnect_returns_connected(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user'], ['status' => 'disconnected']);
        $this->bindFake(new FakeMendeleyClient());

        $this->actingAs($ctx['user'])
            ->postJson(route('mendeley.reconnect'))
            ->assertOk()
            ->assertJson(['status' => 'connected']);

        $this->assertSame(
            'connected',
            MendeleyConnection::where('user_id', $ctx['user']->id)->firstOrFail()->status
        );
    }

    public function test_disconnect_stops_sync_and_save_then_fails(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $fake = $this->bindFake(new FakeMendeleyClient());

        $this->actingAs($ctx['user'])
            ->postJson(route('mendeley.disconnect'))
            ->assertOk()
            ->assertJson(['status' => 'disconnected']);

        $this->assertSame(
            'disconnected',
            MendeleyConnection::where('user_id', $ctx['user']->id)->firstOrFail()->status
        );

        // Save now fails honestly; the fake is never called.
        $this->actingAs($ctx['user'])
            ->postJson($this->saveUrl($ctx))
            ->assertStatus(503);

        $this->assertSame(0, $fake->callsTo('addDocument'));
    }

    public function test_save_dispatches_job_and_status_polls_to_saved(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $this->bindFake(new FakeMendeleyClient());

        // Sync queue driver runs the job inline: the paper is saved right away.
        $this->actingAs($ctx['user'])
            ->postJson($this->saveUrl($ctx))
            ->assertAccepted()
            ->assertJson(['status' => 'queued']);

        $this->assertSame('mendeley-doc-1', $ctx['saved']->fresh()->mendeley_document_id);

        $this->actingAs($ctx['user'])
            ->getJson($this->saveStatusUrl($ctx))
            ->assertOk()
            ->assertJson([
                'status' => 'saved',
                'mendeley_document_id' => 'mendeley-doc-1',
            ]);
    }

    public function test_save_dispatches_job_to_queue(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $this->bindFake(new FakeMendeleyClient());

        Queue::fake();

        $this->actingAs($ctx['user'])
            ->postJson($this->saveUrl($ctx))
            ->assertAccepted();

        Queue::assertPushed(SaveToMendeley::class, fn ($job) => $job->savedPaperId === $ctx['saved']->id);

        // With the job still queued, the status endpoint reports running.
        $this->actingAs($ctx['user'])
            ->getJson($this->saveStatusUrl($ctx))
            ->assertOk()
            ->assertJson(['status' => 'running']);
    }

    public function test_save_runs_pdf_upload_chain_without_breaking_metadata_save(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $this->bindFake(new FakeMendeleyClient());

        // Sync driver runs both jobs inline: the metadata save lands,
        // the upload job runs and skips (vault path is metadata-only),
        // and nothing breaks or leaves a stuck status behind.
        $this->actingAs($ctx['user'])
            ->postJson($this->saveUrl($ctx))
            ->assertAccepted()
            ->assertJson(['status' => 'queued']);

        $this->assertSame('mendeley-doc-1', $ctx['saved']->fresh()->mendeley_document_id);
        $this->assertNull($ctx['saved']->fresh()->pdf_status);
        $this->assertSame(0, MendeleySyncLog::where('direction', 'pdf_upload')->count());

        $this->actingAs($ctx['user'])
            ->getJson($this->saveStatusUrl($ctx))
            ->assertOk()
            ->assertJson(['status' => 'saved']);
    }

    public function test_save_uploads_open_access_pdf_end_to_end_for_oauth_user(): void
    {
        $ctx = $this->workspaceWithPaper(['open_access' => true, 'pdf_url' => 'https://example.org/paper.pdf']);
        MendeleyConnection::factory()->for($ctx['user'])->create([
            'source' => 'oauth',
            'status' => 'connected',
            'access_token' => 'token-1',
            'refresh_token' => 'refresh-1',
            'token_expires_at' => now()->addHour(),
        ]);
        $stub = new StubFullTextService();
        $this->app->instance(FullTextService::class, $stub);

        Http::fake(function ($request) {
            $url = $request->url();

            if ($request->method() === 'POST' && str_contains($url, '/documents')) {
                return Http::response(['id' => 'mendeley-doc-1'], 201);
            }

            if ($request->method() === 'GET' && str_contains($url, '/files')) {
                return Http::response([], 200);
            }

            if ($request->method() === 'POST' && str_contains($url, '/files')) {
                return Http::response(['id' => 'file-1', 'document_id' => 'mendeley-doc-1', 'size' => 19, 'filehash' => 'abc123'], 201);
            }

            return Http::response([], 404);
        });

        $this->actingAs($ctx['user'])
            ->postJson($this->saveUrl($ctx))
            ->assertAccepted();

        $saved = $ctx['saved']->fresh();
        $this->assertSame('mendeley-doc-1', $saved->mendeley_document_id);
        $this->assertSame('uploaded', $saved->pdf_status);
        $this->assertSame('file-1', $saved->mendeley_file_id);
        $this->assertSame('abc123', $saved->pdf_filehash);
        $this->assertNotNull($stub->lastDownloadPath);
        $this->assertFileDoesNotExist($stub->lastDownloadPath);

        $log = MendeleySyncLog::where('direction', 'pdf_upload')->firstOrFail();
        $this->assertSame('done', $log->status);
        $this->assertStringContainsString('file-1', (string) $log->message);
    }

    public function test_save_status_includes_pdf_status_and_file_id(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $ctx['saved']->update([
            'mendeley_document_id' => 'mendeley-doc-1',
            'mendeley_file_id' => 'file-1',
            'pdf_filehash' => 'abc123',
            'pdf_status' => 'uploaded',
        ]);

        $this->actingAs($ctx['user'])
            ->getJson($this->saveStatusUrl($ctx))
            ->assertOk()
            ->assertJson([
                'status' => 'saved',
                'mendeley_document_id' => 'mendeley-doc-1',
                'pdf_status' => 'uploaded',
                'mendeley_file_id' => 'file-1',
            ]);
    }

    public function test_save_retries_pdf_upload_only_from_failed_status(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $ctx['saved']->update(['mendeley_document_id' => 'mendeley-doc-1', 'pdf_status' => 'failed']);
        $this->bindFake(new FakeMendeleyClient());

        Queue::fake();

        $this->actingAs($ctx['user'])
            ->postJson($this->saveUrl($ctx))
            ->assertOk()
            ->assertJson([
                'status' => 'saved',
                'already_saved' => true,
                'pdf_status' => 'failed',
            ]);

        Queue::assertPushed(UploadPdfToMendeley::class, fn ($job) => $job->savedPaperId === $ctx['saved']->id);
        Queue::assertNotPushed(SaveToMendeley::class);
    }

    /**
     * @dataProvider pdfStatusWithoutRetryProvider
     */
    public function test_save_does_not_redispatch_pdf_upload_from_other_statuses(?string $pdfStatus): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $ctx['saved']->update([
            'mendeley_document_id' => 'mendeley-doc-1',
            'mendeley_file_id' => $pdfStatus === 'uploaded' ? 'file-1' : null,
            'pdf_status' => $pdfStatus,
        ]);
        $this->bindFake(new FakeMendeleyClient());

        Queue::fake();

        $this->actingAs($ctx['user'])
            ->postJson($this->saveUrl($ctx))
            ->assertOk()
            ->assertJson(['status' => 'saved', 'already_saved' => true]);

        Queue::assertNotPushed(UploadPdfToMendeley::class);
    }

    /** @return array<string, array{0: string|null}> */
    public static function pdfStatusWithoutRetryProvider(): array
    {
        return [
            'uploaded' => ['uploaded'],
            'pending' => ['pending'],
            'unavailable' => ['unavailable'],
            'metadata only (null)' => [null],
        ];
    }

    public function test_save_returns_already_saved_without_dispatching(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $ctx['saved']->update(['mendeley_document_id' => 'mendeley-doc-9']);
        $fake = $this->bindFake(new FakeMendeleyClient());

        Queue::fake();

        $this->actingAs($ctx['user'])
            ->postJson($this->saveUrl($ctx))
            ->assertOk()
            ->assertJson([
                'status' => 'saved',
                'already_saved' => true,
                'mendeley_document_id' => 'mendeley-doc-9',
            ]);

        Queue::assertNotPushed(SaveToMendeley::class);
        $this->assertSame(0, $fake->callsTo('addDocument'));
    }

    public function test_save_failure_is_reported_via_status_polling(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $this->bindFake(new FakeMendeleyClient(
            addError: MendeleyResult::failure(403, 'Mendeley menolak permintaan ini.')
        ));

        // Sync driver runs the job inline and it fails: the user gets a clear 503.
        $this->actingAs($ctx['user'])
            ->postJson($this->saveUrl($ctx))
            ->assertAccepted();

        $log = MendeleySyncLog::where('direction', 'export')->firstOrFail();
        $this->assertSame('failed', $log->status);

        $this->actingAs($ctx['user'])
            ->getJson($this->saveStatusUrl($ctx))
            ->assertOk()
            ->assertJson(['status' => 'failed']);
    }

    public function test_save_job_rate_limit_releases_then_retry_succeeds(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $fake = $this->bindFake(new FakeMendeleyClient(
            addError: MendeleyResult::failure(429, 'Batas laju.', rateLimited: true)
        ));

        $this->actingAs($ctx['user'])
            ->postJson($this->saveUrl($ctx))
            ->assertAccepted();

        // Sync driver does not re-run a released job: the log stays running.
        $log = MendeleySyncLog::where('direction', 'export')->firstOrFail();
        $this->assertSame('running', $log->status);
        $this->assertSame(1, $fake->callsTo('addDocument'));

        // The limit is gone: a manual retry finishes the save.
        $fake->addError = null;
        SaveToMendeley::dispatch($ctx['saved']->id);

        $this->assertSame('mendeley-doc-1', $ctx['saved']->fresh()->mendeley_document_id);
        $this->assertSame('done', $log->fresh()->status);
    }

    public function test_import_dispatches_job_and_imports_documents(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $this->bindFake(new FakeMendeleyClient(documents: [
            [
                'id' => 'm-new',
                'title' => 'Paper Benar-Benar Baru',
                'authors' => [['first_name' => 'Citra', 'last_name' => 'Dewi']],
                'year' => 2024,
                'identifiers' => ['doi' => '10.1000/baru.1'],
                'source' => 'Journal Z',
                'abstract' => 'Abstrak baru.',
            ],
        ]));

        // Sync driver runs the job inline.
        $this->actingAs($ctx['user'])
            ->postJson($this->importUrl($ctx))
            ->assertAccepted()
            ->assertJson(['status' => 'queued']);

        $this->assertSame(2, $ctx['project']->savedPapers()->count());

        $log = MendeleySyncLog::where('direction', 'import')->firstOrFail();
        $this->assertSame('done', $log->status);
        $this->assertSame(1, $log->imported_count);

        $this->actingAs($ctx['user'])
            ->getJson($this->importStatusUrl($ctx))
            ->assertOk()
            ->assertJson([
                'status' => 'done',
                'imported_count' => 1,
            ]);
    }

    public function test_import_dispatches_job_to_queue(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $this->bindFake(new FakeMendeleyClient());

        Queue::fake();

        $this->actingAs($ctx['user'])
            ->postJson($this->importUrl($ctx))
            ->assertAccepted();

        Queue::assertPushed(ImportFromMendeley::class, fn ($job) => $job->projectId === $ctx['project']->id);

        $this->actingAs($ctx['user'])
            ->getJson($this->importStatusUrl($ctx))
            ->assertOk()
            ->assertJson(['status' => 'running']);
    }

    public function test_import_failure_is_reported_via_status_polling(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $this->bindFake(new FakeMendeleyClient(
            listError: MendeleyResult::failure(401, 'Akses Mendeley ditolak.', unauthorized: true)
        ));

        // The job fails async: the import is accepted, the failure is in the log.
        $this->actingAs($ctx['user'])
            ->postJson($this->importUrl($ctx))
            ->assertAccepted();

        $log = MendeleySyncLog::where('direction', 'import')->firstOrFail();
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('ditolak', $log->message ?? '');

        $this->actingAs($ctx['user'])
            ->getJson($this->importStatusUrl($ctx))
            ->assertOk()
            ->assertJson(['status' => 'failed']);
    }

    public function test_import_returns_503_when_disconnected(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user'], ['status' => 'disconnected']);
        $fake = $this->bindFake(new FakeMendeleyClient());

        $this->actingAs($ctx['user'])
            ->postJson($this->importUrl($ctx))
            ->assertStatus(503);

        $this->assertSame(0, $fake->callsTo('listDocuments'));
    }

    public function test_saved_paper_show_contains_mendeley_prop(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $this->bindFake(new FakeMendeleyClient());

        $this->actingAs($ctx['user'])
            ->get(route('projects.papers.show', [
                'project' => $ctx['project']->id,
                'savedPaper' => $ctx['saved']->id,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/SavedPapers/Show')
                ->where('mendeley.connected', true)
                ->where('mendeley.document_id', null)
            );
    }

    public function test_saved_papers_index_contains_mendeley_prop(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $this->bindFake(new FakeMendeleyClient());

        $this->actingAs($ctx['user'])
            ->get(route('projects.papers.index', ['project' => $ctx['project']->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Projects/SavedPapers/Index')
                ->where('mendeley.connected', true)
                ->where('mendeley.lastImport', null)
            );
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $ctx = $this->workspaceWithPaper();

        $this->getJson(route('mendeley.status'))
            ->assertUnauthorized();

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'));
    }

    public function test_other_users_project_returns_404(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $this->bindFake(new FakeMendeleyClient());

        $other = User::factory()->create();

        $this->actingAs($other)
            ->postJson($this->saveUrl($ctx))
            ->assertNotFound();

        $this->actingAs($other)
            ->postJson($this->importUrl($ctx))
            ->assertNotFound();

        $this->actingAs($other)
            ->getJson(route('mendeley.status'))
            ->assertOk()
            ->assertJson(['status' => 'disconnected']);
    }
}
