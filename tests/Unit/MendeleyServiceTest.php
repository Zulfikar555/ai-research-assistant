<?php

namespace Tests\Unit;

use App\Models\MendeleyConnection;
use App\Models\MendeleySyncLog;
use App\Models\Paper;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use App\Services\AcademicSearch\PaperNormalizer;
use App\Services\Mendeley\MendeleyRateLimitedException;
use App\Services\Mendeley\MendeleyResult;
use App\Services\Mendeley\MendeleyService;
use App\Services\Mendeley\MendeleyUnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeMendeleyClient;
use Tests\TestCase;

class MendeleyServiceTest extends TestCase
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

    private function service(FakeMendeleyClient $fake): MendeleyService
    {
        return new MendeleyService($fake);
    }

    public function test_save_paper_stores_mendeley_document_id_and_logs_done(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $fake = new FakeMendeleyClient();

        $result = $this->service($fake)->savePaper($ctx['saved']);

        $this->assertFalse($result['already_saved']);
        $this->assertSame('mendeley-doc-1', $result['mendeley_document_id']);
        $this->assertSame('mendeley-doc-1', $ctx['saved']->fresh()->mendeley_document_id);
        $this->assertSame(1, $fake->callsTo('addDocument'));

        $log = MendeleySyncLog::where('direction', 'export')->firstOrFail();
        $this->assertSame('done', $log->status);
        $this->assertSame(1, $log->imported_count);
    }

    public function test_save_paper_is_idempotent_when_already_saved(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $ctx['saved']->update(['mendeley_document_id' => 'mendeley-doc-9']);
        $fake = new FakeMendeleyClient();

        $result = $this->service($fake)->savePaper($ctx['saved']);

        $this->assertTrue($result['already_saved']);
        $this->assertSame('mendeley-doc-9', $result['mendeley_document_id']);
        $this->assertSame(0, $fake->callsTo('addDocument'));
        $this->assertSame(0, MendeleySyncLog::count());
    }

    public function test_save_paper_reuses_id_from_same_paper_in_another_project(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);

        $otherProject = ResearchProject::factory()->for($ctx['user'])->create(['title' => 'Riset Lain']);
        SavedPaper::factory()->for($otherProject, 'project')->for($ctx['paper'], 'paper')->create([
            'mendeley_document_id' => 'mendeley-doc-7',
        ]);

        $fake = new FakeMendeleyClient();

        $result = $this->service($fake)->savePaper($ctx['saved']);

        $this->assertTrue($result['already_saved']);
        $this->assertSame('mendeley-doc-7', $result['mendeley_document_id']);
        $this->assertSame('mendeley-doc-7', $ctx['saved']->fresh()->mendeley_document_id);
        $this->assertSame(0, $fake->callsTo('addDocument'));
    }

    public function test_save_paper_throws_when_disconnected(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user'], ['status' => 'disconnected']);
        $fake = new FakeMendeleyClient();

        $this->expectException(MendeleyUnavailableException::class);

        try {
            $this->service($fake)->savePaper($ctx['saved']);
        } finally {
            $this->assertSame(0, $fake->callsTo('addDocument'));
        }
    }

    public function test_save_paper_failure_is_logged_and_thrown(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $fake = new FakeMendeleyClient(
            addError: MendeleyResult::failure(403, 'Mendeley menolak permintaan ini.')
        );

        try {
            $this->service($fake)->savePaper($ctx['saved']);
            $this->fail('Expected MendeleyUnavailableException.');
        } catch (MendeleyUnavailableException $exception) {
            $this->assertStringContainsString('Mendeley menolak', $exception->getMessage());
        }

        $this->assertNull($ctx['saved']->fresh()->mendeley_document_id);
        $log = MendeleySyncLog::where('direction', 'export')->firstOrFail();
        $this->assertSame('failed', $log->status);
    }

    public function test_save_paper_rate_limited_throws_rate_limited_exception(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $fake = new FakeMendeleyClient(
            addError: MendeleyResult::failure(429, 'Batas laju Mendeley tercapai.', rateLimited: true)
        );

        $this->expectException(MendeleyRateLimitedException::class);
        $this->service($fake)->savePaper($ctx['saved']);
    }

    public function test_import_dedupes_by_doi_and_by_title_year(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);

        // Existing paper with the same DOI as the first Mendeley doc.
        $existingByDoi = Paper::factory()->create([
            'doi' => '10.1000/doi-dup',
            'title' => 'Judul Lama yang Sama DOI-nya',
            'title_key' => PaperNormalizer::titleKey('Judul Lama yang Sama DOI-nya'),
            'year' => 2023,
        ]);
        SavedPaper::factory()->for($ctx['project'], 'project')->for($existingByDoi, 'paper')->create();

        // Existing paper with the same title + year as the second doc (no DOI).
        $existingByTitle = Paper::factory()->create([
            'doi' => null,
            'title' => 'Paper Tanpa DOI',
            'title_key' => PaperNormalizer::titleKey('Paper Tanpa DOI'),
            'year' => 2022,
        ]);
        SavedPaper::factory()->for($ctx['project'], 'project')->for($existingByTitle, 'paper')->create();

        $fake = new FakeMendeleyClient(documents: [
            [
                'id' => 'm-doi',
                'title' => 'Judul Baru Tapi DOI Sama',
                'authors' => [['first_name' => 'Ana', 'last_name' => 'Budi']],
                'year' => 2023,
                'identifiers' => ['doi' => '10.1000/doi-dup'],
                'source' => 'Journal X',
            ],
            [
                'id' => 'm-title',
                'title' => 'Paper Tanpa DOI',
                'authors' => [],
                'year' => 2022,
                'identifiers' => [],
                'source' => 'Journal Y',
            ],
            [
                'id' => 'm-new',
                'title' => 'Paper Benar-Benar Baru',
                'authors' => [['first_name' => 'Citra', 'last_name' => 'Dewi']],
                'year' => 2024,
                'identifiers' => ['doi' => '10.1000/baru.1'],
                'source' => 'Journal Z',
                'abstract' => 'Abstrak baru.',
            ],
        ]);

        $result = $this->service($fake)->importDocuments($ctx['project'], 100);

        $this->assertSame(['imported' => 1, 'skipped' => 2, 'failed' => 0], $result);
        $this->assertSame(4, $ctx['project']->savedPapers()->count());

        // The imported row remembers its Mendeley id (later saves are no-ops).
        $imported = $ctx['project']->savedPapers()
            ->whereHas('paper', fn ($q) => $q->where('doi', '10.1000/baru.1'))
            ->firstOrFail();
        $this->assertSame('m-new', $imported->mendeley_document_id);

        $log = MendeleySyncLog::where('direction', 'import')->firstOrFail();
        $this->assertSame('done', $log->status);
        $this->assertSame(1, $log->imported_count);
        $this->assertSame(2, $log->skipped_count);
    }

    public function test_import_skips_documents_without_title_as_failed(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $fake = new FakeMendeleyClient(documents: [
            ['id' => 'm-empty', 'title' => '   ', 'authors' => [], 'year' => 2024, 'identifiers' => []],
            ['id' => 'm-ok', 'title' => 'Paper Bagus', 'authors' => [], 'year' => 2024, 'identifiers' => []],
        ]);

        $result = $this->service($fake)->importDocuments($ctx['project'], 100);

        $this->assertSame(['imported' => 1, 'skipped' => 0, 'failed' => 1], $result);

        $log = MendeleySyncLog::where('direction', 'import')->firstOrFail();
        $this->assertSame('partial', $log->status);
    }

    public function test_import_throws_when_disconnected(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user'], ['status' => 'disconnected']);
        $fake = new FakeMendeleyClient();

        $this->expectException(MendeleyUnavailableException::class);

        try {
            $this->service($fake)->importDocuments($ctx['project'], 100);
        } finally {
            $this->assertSame(0, $fake->callsTo('listDocuments'));
        }
    }

    public function test_import_rate_limited_throws_rate_limited_exception(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $fake = new FakeMendeleyClient(
            listError: MendeleyResult::failure(429, 'Batas laju.', rateLimited: true)
        );

        $this->expectException(MendeleyRateLimitedException::class);
        $this->service($fake)->importDocuments($ctx['project'], 100);
    }

    public function test_disconnect_disables_sync_and_save_throws(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $service = $this->service(new FakeMendeleyClient());

        $this->assertTrue($service->isConnected($ctx['user']));

        $connection = $service->disconnect($ctx['user']);

        $this->assertSame('disconnected', $connection->status);
        $this->assertFalse($service->isConnected($ctx['user']));
        $this->assertFalse($this->service(new FakeMendeleyClient())->isConnected($ctx['user']));

        $this->expectException(MendeleyUnavailableException::class);
        $this->service(new FakeMendeleyClient())->savePaper($ctx['saved']);
    }

    public function test_status_summary_uses_live_profile_and_caches_it(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $fake = new FakeMendeleyClient(documents: [
            ['id' => 'm-1', 'title' => 'Satu', 'year' => 2024],
            ['id' => 'm-2', 'title' => 'Dua', 'year' => 2024],
        ]);
        $service = $this->service($fake);

        $first = $service->statusSummary($ctx['user']);

        $this->assertSame('connected', $first['status']);
        $this->assertSame('Test User', $first['profile_name']);
        $this->assertSame('test@example.org', $first['profile_email']);
        $this->assertSame(2, $first['library_count']);
        $this->assertSame(1, $fake->callsTo('profile'));

        // Second call within the cache window: no new live call.
        $service->statusSummary($ctx['user']);
        $this->assertSame(1, $fake->callsTo('profile'));

        // Fresh check calls the API again.
        $service->statusSummary($ctx['user'], fresh: true);
        $this->assertSame(2, $fake->callsTo('profile'));
    }

    public function test_status_summary_disconnected_does_not_call_the_api(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user'], ['status' => 'disconnected']);
        $fake = new FakeMendeleyClient();

        $summary = $this->service($fake)->statusSummary($ctx['user']);

        $this->assertSame('disconnected', $summary['status']);
        $this->assertSame(0, $fake->callsTo('profile'));
        $this->assertSame(0, $fake->callsTo('listDocuments'));
    }

    public function test_status_summary_unauthorized_marks_connection_unavailable(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        $fake = new FakeMendeleyClient(
            profileError: MendeleyResult::failure(401, 'Akses Mendeley ditolak.', unauthorized: true)
        );

        $summary = $this->service($fake)->statusSummary($ctx['user']);

        $this->assertSame('unavailable', $summary['status']);
        $this->assertStringContainsString('ditolak', $summary['last_error'] ?? '');
        $this->assertSame(
            'unavailable',
            MendeleyConnection::where('user_id', $ctx['user']->id)->firstOrFail()->status
        );
    }

    public function test_reconnect_after_disconnect_runs_live_check(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user'], ['status' => 'disconnected']);
        $fake = new FakeMendeleyClient();
        $service = $this->service($fake);

        $summary = $service->reconnect($ctx['user']);

        $this->assertSame('connected', $summary['status']);
        $this->assertSame(1, $fake->callsTo('profile'));
        $this->assertTrue($service->isConnected($ctx['user']));
    }

    // ---- Not configured (hosted deployment without the helper) ----

    public function test_is_configured_false_when_helper_path_is_missing(): void
    {
        config()->set('mendeley.helper_path', '/definitely/not/here.py');

        $this->assertFalse($this->service(new FakeMendeleyClient())->isConfigured());
    }

    public function test_status_summary_reports_not_configured_without_touching_database(): void
    {
        $ctx = $this->workspaceWithPaper();
        config()->set('mendeley.helper_path', '/definitely/not/here.py');
        $fake = new FakeMendeleyClient();

        $summary = $this->service($fake)->statusSummary($ctx['user']);

        $this->assertSame('not_configured', $summary['status']);
        $this->assertStringContainsString('tidak dikonfigurasi', $summary['last_error'] ?? '');
        $this->assertSame(0, $fake->callsTo('profile'));
        $this->assertDatabaseCount('mendeley_connections', 0);
    }

    public function test_save_paper_throws_not_configured_when_helper_missing(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        config()->set('mendeley.helper_path', '');

        $this->expectException(MendeleyUnavailableException::class);
        $this->expectExceptionMessage('tidak dikonfigurasi');

        $this->service(new FakeMendeleyClient())->savePaper($ctx['saved']);
    }

    public function test_import_documents_throws_not_configured_when_helper_missing(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);
        config()->set('mendeley.helper_path', '/definitely/not/here.py');

        $this->expectException(MendeleyUnavailableException::class);
        $this->expectExceptionMessage('tidak dikonfigurasi');

        $this->service(new FakeMendeleyClient())->importDocuments($ctx['project']);
    }
}
