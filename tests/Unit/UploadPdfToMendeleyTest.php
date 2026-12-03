<?php

namespace Tests\Unit;

use App\Jobs\UploadPdfToMendeley;
use App\Models\MendeleyConnection;
use App\Models\MendeleySyncLog;
use App\Models\Paper;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use App\Services\Mendeley\HttpMendeleyClient;
use App\Services\Mendeley\MendeleyOAuthClient;
use App\Services\Mendeley\MendeleyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeMendeleyClient;
use Tests\Support\StubFullTextService;
use Tests\TestCase;

class UploadPdfToMendeleyTest extends TestCase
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

        $saved = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create([
            'mendeley_document_id' => 'mendeley-doc-1',
        ]);

        return ['user' => $user, 'project' => $project, 'paper' => $paper, 'saved' => $saved];
    }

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

    public function test_job_skips_missing_row(): void
    {
        $ctx = $this->workspaceWithPaper();
        $service = new MendeleyService(new FakeMendeleyClient());

        // Must not throw; nothing to do.
        (new UploadPdfToMendeley(999999))->handle($service);

        $this->assertSame(0, count(Http::recorded()));
    }

    public function test_job_skips_when_no_document_id(): void
    {
        $ctx = $this->workspaceWithPaper();
        $ctx['saved']->update(['mendeley_document_id' => null]);
        $service = new MendeleyService(new FakeMendeleyClient());

        (new UploadPdfToMendeley($ctx['saved']->id))->handle($service);

        $this->assertSame(0, count(Http::recorded()));
    }

    public function test_job_skips_when_already_uploaded(): void
    {
        $ctx = $this->workspaceWithPaper();
        $ctx['saved']->update(['mendeley_file_id' => 'file-1', 'pdf_status' => 'uploaded']);
        $service = new MendeleyService(new FakeMendeleyClient());

        (new UploadPdfToMendeley($ctx['saved']->id))->handle($service);

        $this->assertSame(0, count(Http::recorded()));
    }

    public function test_job_uploads_and_deletes_temp_file_after_success(): void
    {
        $ctx = $this->workspaceWithPaper();
        $stub = new StubFullTextService();
        $service = $this->oauthService($ctx['user'], $stub);

        $this->fakeFilesApi(
            [Http::response([], 200)],
            [Http::response(['id' => 'file-1', 'document_id' => 'mendeley-doc-1', 'size' => 19, 'filehash' => 'abc123'], 201)]
        );

        (new UploadPdfToMendeley($ctx['saved']->id))->handle($service);

        $this->assertSame('uploaded', $ctx['saved']->fresh()->pdf_status);
        $this->assertSame('file-1', $ctx['saved']->fresh()->mendeley_file_id);
        $this->assertNotNull($stub->lastDownloadPath);
        $this->assertFileDoesNotExist($stub->lastDownloadPath);
    }

    public function test_job_deletes_temp_file_and_marks_failed_on_final_attempt(): void
    {
        $ctx = $this->workspaceWithPaper();
        $stub = new StubFullTextService();
        $stub->downloadResult = ['error' => 'Unduhan PDF gagal (HTTP 500).'];
        $service = $this->oauthService($ctx['user'], $stub);

        $this->fakeFilesApi([Http::response([], 200)], []);

        // tries=1: the first attempt IS the final attempt, so the
        // transient failure lands straight on 'failed'.
        $job = new UploadPdfToMendeley($ctx['saved']->id);
        $job->tries = 1;
        $job->handle($service);

        $this->assertSame('failed', $ctx['saved']->fresh()->pdf_status);
        $this->assertNotNull($stub->lastDownloadPath);
        $this->assertFileDoesNotExist($stub->lastDownloadPath);

        $log = MendeleySyncLog::where('direction', 'pdf_upload')->firstOrFail();
        $this->assertSame('failed', $log->status);
    }

    public function test_job_releases_on_rate_limit_instead_of_failing(): void
    {
        $ctx = $this->workspaceWithPaper();
        $stub = new StubFullTextService();
        $service = $this->oauthService($ctx['user'], $stub);

        $this->fakeFilesApi(
            [Http::response(['message' => 'Too Many Requests'], 429, ['Retry-After' => '45'])],
            []
        );

        // attempts()=1 < tries=3: the job releases (a no-op without a
        // real queue job in this direct call) and leaves the row alone.
        (new UploadPdfToMendeley($ctx['saved']->id))->handle($service);

        $this->assertNull($ctx['saved']->fresh()->pdf_status);
        $this->assertSame(0, MendeleySyncLog::where('direction', 'pdf_upload')->where('status', 'failed')->count());
    }
}
