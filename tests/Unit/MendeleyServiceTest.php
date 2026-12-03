<?php

namespace Tests\Unit;

use App\Models\MendeleyConnection;
use App\Models\MendeleySyncLog;
use App\Models\Paper;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use App\Services\AcademicSearch\PaperNormalizer;
use App\Services\Mendeley\HttpMendeleyClient;
use App\Services\Mendeley\MendeleyOAuthClient;
use App\Services\Mendeley\MendeleyRateLimitedException;
use App\Services\Mendeley\MendeleyResult;
use App\Services\Mendeley\MendeleyService;
use App\Services\Mendeley\MendeleyUnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeMendeleyClient;
use Tests\Support\StubFullTextService;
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

    // ---- uploadPdf (Fase 11) ----

    private function oauthService(User $user, StubFullTextService $fullText): MendeleyService
    {
        $connection = MendeleyConnection::factory()->for($user)->create([
            'source' => 'oauth',
            'status' => 'connected',
            'access_token' => 'token-1',
            'refresh_token' => 'refresh-1',
            'token_expires_at' => now()->addHour(),
        ]);

        return new MendeleyService(
            new HttpMendeleyClient($connection, new MendeleyOAuthClient),
            null,
            $fullText
        );
    }

    /**
     * Fake the /files endpoints with per-call response queues: each
     * GET /files pops the next list response, each POST /files pops
     * the next upload response.
     *
     * @param  array<int, \Illuminate\Http\Client\Response>  $list
     * @param  array<int, \Illuminate\Http\Client\Response>  $upload
     */
    private function fakeFilesApi(array $list, array $upload): void
    {
        Http::fake(function ($request) use (&$list, &$upload) {
            if (! str_contains($request->url(), '/files')) {
                return Http::response([], 404);
            }

            if ($request->method() === 'GET') {
                return array_shift($list) ?? Http::response([], 200);
            }

            return array_shift($upload) ?? Http::response([], 201);
        });
    }

    private function savedWithDocument(SavedPaper $saved, string $documentId = 'mendeley-doc-1'): SavedPaper
    {
        $saved->update(['mendeley_document_id' => $documentId]);

        return $saved->fresh();
    }

    public function test_upload_pdf_happy_path_stores_file_id_and_deletes_temp_file(): void
    {
        $ctx = $this->workspaceWithPaper(['open_access' => true, 'pdf_url' => 'https://example.org/paper.pdf']);
        $saved = $this->savedWithDocument($ctx['saved']);
        $stub = new StubFullTextService();
        $service = $this->oauthService($ctx['user'], $stub);

        // '%PDF-1.4 stub bytes' is 19 bytes — the fake size matches so
        // no size-mismatch warning is expected.
        $this->fakeFilesApi(
            [Http::response([], 200)],
            [Http::response(['id' => 'file-1', 'document_id' => 'mendeley-doc-1', 'size' => 19, 'filehash' => 'abc123'], 201)]
        );

        $result = $service->uploadPdf($saved);

        $this->assertSame(['uploaded' => true, 'mendeley_file_id' => 'file-1'], $result);
        $this->assertSame('uploaded', $saved->fresh()->pdf_status);
        $this->assertSame('file-1', $saved->fresh()->mendeley_file_id);
        $this->assertSame('abc123', $saved->fresh()->pdf_filehash);
        $this->assertSame(1, $stub->downloadCalls);
        $this->assertNotNull($stub->lastDownloadPath);
        $this->assertFileDoesNotExist($stub->lastDownloadPath);

        $log = MendeleySyncLog::where('direction', 'pdf_upload')->firstOrFail();
        $this->assertSame('done', $log->status);
        $this->assertStringContainsString('file-1', (string) $log->message);
    }

    public function test_upload_pdf_marks_unavailable_when_no_open_access_pdf(): void
    {
        $ctx = $this->workspaceWithPaper();
        $saved = $this->savedWithDocument($ctx['saved']);
        $stub = new StubFullTextService();
        $stub->downloadResult = [
            'error' => 'Tidak ada PDF open access untuk paper ini (bukan open access, atau tidak ada tautan PDF pada metadata).',
            'unavailable' => true,
        ];

        $this->fakeFilesApi([Http::response([], 200)], []);

        $result = $this->oauthService($ctx['user'], $stub)->uploadPdf($saved);

        $this->assertSame(['unavailable' => true], $result);
        $this->assertSame('unavailable', $saved->fresh()->pdf_status);
        $this->assertSame('mendeley-doc-1', $saved->fresh()->mendeley_document_id);
        $this->assertSame(1, count(Http::recorded()));

        $log = MendeleySyncLog::where('direction', 'pdf_upload')->firstOrFail();
        $this->assertSame('done', $log->status);
        $this->assertStringContainsString('Tidak ada PDF open access', (string) $log->message);
    }

    public function test_upload_pdf_skips_when_already_uploaded_locally(): void
    {
        $ctx = $this->workspaceWithPaper();
        $saved = $this->savedWithDocument($ctx['saved']);
        $saved->update(['mendeley_file_id' => 'file-1', 'pdf_status' => 'uploaded']);
        $this->connect($ctx['user']);

        $result = $this->service(new FakeMendeleyClient())->uploadPdf($saved->fresh());

        $this->assertSame(['already_uploaded' => true, 'mendeley_file_id' => 'file-1'], $result);
        $this->assertSame(0, count(Http::recorded()));
    }

    public function test_upload_pdf_reuses_file_from_another_saved_paper(): void
    {
        $ctx = $this->workspaceWithPaper();
        $saved = $this->savedWithDocument($ctx['saved']);

        $otherProject = ResearchProject::factory()->for($ctx['user'])->create();
        SavedPaper::factory()->for($otherProject, 'project')->for($ctx['paper'], 'paper')->create([
            'mendeley_document_id' => 'mendeley-doc-9',
            'mendeley_file_id' => 'file-9',
            'pdf_filehash' => 'hash-9',
            'pdf_status' => 'uploaded',
        ]);

        $result = $this->oauthService($ctx['user'], new StubFullTextService())->uploadPdf($saved);

        $this->assertSame(['already_uploaded' => true, 'mendeley_file_id' => 'file-9'], $result);
        $this->assertSame('file-9', $saved->fresh()->mendeley_file_id);
        $this->assertSame('hash-9', $saved->fresh()->pdf_filehash);
        $this->assertSame('uploaded', $saved->fresh()->pdf_status);
        $this->assertSame(0, count(Http::recorded()));
    }

    public function test_upload_pdf_adopts_existing_remote_file_without_downloading(): void
    {
        $ctx = $this->workspaceWithPaper();
        $saved = $this->savedWithDocument($ctx['saved']);
        $stub = new StubFullTextService();

        $this->fakeFilesApi(
            [Http::response([['id' => 'file-2', 'document_id' => 'mendeley-doc-1', 'size' => 19, 'filehash' => 'h2']], 200)],
            []
        );

        $result = $this->oauthService($ctx['user'], $stub)->uploadPdf($saved);

        $this->assertSame(['already_uploaded' => true, 'mendeley_file_id' => 'file-2'], $result);
        $this->assertSame('file-2', $saved->fresh()->mendeley_file_id);
        $this->assertSame('h2', $saved->fresh()->pdf_filehash);
        $this->assertSame('uploaded', $saved->fresh()->pdf_status);
        $this->assertSame(0, $stub->downloadCalls);
    }

    public function test_upload_pdf_adopts_after_400_reupload(): void
    {
        $ctx = $this->workspaceWithPaper();
        $saved = $this->savedWithDocument($ctx['saved']);
        $stub = new StubFullTextService();

        $this->fakeFilesApi(
            [
                Http::response([], 200),
                Http::response([['id' => 'file-3', 'document_id' => 'mendeley-doc-1', 'size' => 19, 'filehash' => 'h3']], 200),
            ],
            [Http::response(['message' => 'A file already exists for this document.'], 400)]
        );

        $result = $this->oauthService($ctx['user'], $stub)->uploadPdf($saved);

        $this->assertSame(['already_uploaded' => true, 'mendeley_file_id' => 'file-3'], $result);
        $this->assertSame('file-3', $saved->fresh()->mendeley_file_id);
        $this->assertSame('uploaded', $saved->fresh()->pdf_status);
        $this->assertSame(1, $stub->downloadCalls);
    }

    public function test_upload_pdf_rate_limit_throws_with_retry_after(): void
    {
        $ctx = $this->workspaceWithPaper();
        $saved = $this->savedWithDocument($ctx['saved']);

        $this->fakeFilesApi(
            [Http::response(['message' => 'Too Many Requests'], 429, ['Retry-After' => '45'])],
            []
        );

        try {
            $this->oauthService($ctx['user'], new StubFullTextService())->uploadPdf($saved);
            $this->fail('Expected MendeleyRateLimitedException.');
        } catch (MendeleyRateLimitedException $exception) {
            $this->assertSame(45, $exception->retryAfter);
        }

        // The rate limit hit before 'pending' was set: nothing is stuck.
        $this->assertNull($saved->fresh()->pdf_status);
    }

    public function test_upload_pdf_skips_on_vault_client_and_keeps_status_null(): void
    {
        $ctx = $this->workspaceWithPaper();
        $saved = $this->savedWithDocument($ctx['saved']);
        $this->connect($ctx['user']);
        $fake = new FakeMendeleyClient();

        $result = $this->service($fake)->uploadPdf($saved);

        $this->assertSame(['skipped' => true, 'reason' => 'vault'], $result);
        $this->assertNull($saved->fresh()->pdf_status);
        $this->assertNull($saved->fresh()->mendeley_file_id);
        $this->assertSame(0, $fake->callsTo('listFiles'));
        $this->assertSame(0, $fake->callsTo('uploadFile'));
    }

    public function test_upload_pdf_skips_without_document_id(): void
    {
        $ctx = $this->workspaceWithPaper();
        $this->connect($ctx['user']);

        $result = $this->service(new FakeMendeleyClient())->uploadPdf($ctx['saved']);

        $this->assertSame(['skipped' => true], $result);
        $this->assertSame(0, count(Http::recorded()));
    }

    public function test_upload_pdf_marks_failed_on_permanent_download_error(): void
    {
        $ctx = $this->workspaceWithPaper();
        $saved = $this->savedWithDocument($ctx['saved']);
        $stub = new StubFullTextService();
        $stub->downloadResult = ['error' => 'PDF terlalu besar (25.0 MB, batas 20 MB).'];

        $this->fakeFilesApi([Http::response([], 200)], []);

        $result = $this->oauthService($ctx['user'], $stub)->uploadPdf($saved);

        $this->assertSame(['failed' => true, 'message' => 'PDF terlalu besar (25.0 MB, batas 20 MB).'], $result);
        $this->assertSame('failed', $saved->fresh()->pdf_status);
        $this->assertSame(1, count(Http::recorded()));

        $log = MendeleySyncLog::where('direction', 'pdf_upload')->firstOrFail();
        $this->assertSame('failed', $log->status);
    }

    public function test_upload_pdf_throws_on_transient_download_error_and_keeps_pending(): void
    {
        $ctx = $this->workspaceWithPaper();
        $saved = $this->savedWithDocument($ctx['saved']);
        $stub = new StubFullTextService();
        $stub->downloadResult = ['error' => 'Unduhan PDF gagal (HTTP 500).'];

        $this->fakeFilesApi([Http::response([], 200)], []);

        $this->expectException(MendeleyUnavailableException::class);
        $this->expectExceptionMessage('Unduhan PDF gagal (HTTP 500).');

        try {
            $this->oauthService($ctx['user'], $stub)->uploadPdf($saved);
        } finally {
            // The job retries transient failures, so the row stays
            // 'pending' until the final attempt marks it failed.
            $this->assertSame('pending', $saved->fresh()->pdf_status);
            $this->assertNotNull($stub->lastDownloadPath);
            $this->assertFileDoesNotExist($stub->lastDownloadPath);
        }
    }

    public function test_upload_pdf_marks_failed_on_403_upload(): void
    {
        $ctx = $this->workspaceWithPaper();
        $saved = $this->savedWithDocument($ctx['saved']);

        $this->fakeFilesApi(
            [Http::response([], 200)],
            [Http::response(['message' => 'Forbidden'], 403)]
        );

        $result = $this->oauthService($ctx['user'], new StubFullTextService())->uploadPdf($saved);

        $this->assertSame(['failed' => true, 'message' => 'Mendeley menolak permintaan ini. Periksa izin aplikasi Mendeley.'], $result);
        $this->assertSame('failed', $saved->fresh()->pdf_status);
    }

    public function test_upload_pdf_skips_when_disabled_by_config(): void
    {
        config(['mendeley.pdf_upload.enabled' => false]);

        $ctx = $this->workspaceWithPaper();
        $saved = $this->savedWithDocument($ctx['saved']);

        $result = $this->oauthService($ctx['user'], new StubFullTextService())->uploadPdf($saved);

        $this->assertSame(['skipped' => true, 'reason' => 'disabled'], $result);
        $this->assertNull($saved->fresh()->pdf_status);
        $this->assertSame(0, count(Http::recorded()));
    }
}
