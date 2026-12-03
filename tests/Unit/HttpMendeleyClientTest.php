<?php

namespace Tests\Unit;

use App\Models\MendeleyConnection;
use App\Models\User;
use App\Services\Mendeley\HttpMendeleyClient;
use App\Services\Mendeley\MendeleyOAuthClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HttpMendeleyClientTest extends TestCase
{
    use RefreshDatabase;

    private function connection(array $overrides = []): MendeleyConnection
    {
        $user = User::factory()->create();

        return MendeleyConnection::factory()->for($user)->create(array_merge([
            'source' => 'oauth',
            'status' => 'connected',
            'access_token' => 'token-1',
            'refresh_token' => 'refresh-1',
            'token_expires_at' => now()->addHour(),
        ], $overrides));
    }

    private function client(MendeleyConnection $connection): HttpMendeleyClient
    {
        return new HttpMendeleyClient($connection, new MendeleyOAuthClient);
    }

    public function test_profile_returns_parsed_profile(): void
    {
        $connection = $this->connection();

        Http::fake([
            'api.mendeley.com/profiles/me' => Http::response([
                'id' => 'mendeley-user-1',
                'display_name' => 'Test User',
                'email' => 'test@example.org',
            ], 200),
        ]);

        $result = $this->client($connection)->profile();

        $this->assertTrue($result->ok);
        $this->assertSame('Test User', $result->data['display_name']);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/profiles/me')
                && ($request->header('Authorization')[0] ?? '') === 'Bearer token-1'
                && ($request->header('Accept')[0] ?? '') === '*/*';
        });
    }

    public function test_list_documents_returns_list(): void
    {
        $connection = $this->connection();

        Http::fake([
            'api.mendeley.com/documents*' => Http::response([
                ['id' => 'doc-1', 'title' => 'Paper Satu'],
                ['id' => 'doc-2', 'title' => 'Paper Dua'],
            ], 200),
        ]);

        $result = $this->client($connection)->listDocuments(10);

        $this->assertTrue($result->ok);
        $this->assertCount(2, $result->data);
    }

    public function test_add_document_uses_vendor_media_type_and_full_payload(): void
    {
        $connection = $this->connection();

        Http::fake([
            'api.mendeley.com/documents' => Http::response(['id' => 'doc-new'], 201),
        ]);

        $result = $this->client($connection)->addDocument([
            'title' => 'Survei Daring',
            'type' => 'journal',
            'doi' => '10.1000/abc.123',
            'authors' => ['Siti Aminah', 'Budi Santoso'],
            'year' => 2024,
            'source' => 'Journal of Research Automation',
            'abstract' => 'Abstrak singkat.',
        ]);

        $this->assertTrue($result->ok);
        $this->assertSame('doc-new', $result->data['id']);

        Http::assertSent(function ($request) {
            $contentType = $request->header('Content-Type')[0] ?? '';
            $accept = $request->header('Accept')[0] ?? '';
            $data = $request->data();

            return $request->method() === 'POST'
                && str_contains($request->url(), '/documents')
                && $contentType === 'application/vnd.mendeley-document.1+json'
                && $accept === 'application/vnd.mendeley-document.1+json'
                && $data['title'] === 'Survei Daring'
                && $data['identifiers']['doi'] === '10.1000/abc.123'
                && $data['year'] === 2024
                && $data['authors'][0] === ['first_name' => 'Siti', 'last_name' => 'Aminah'];
        });
    }

    /**
     * Regression: Mendeley answers 406 to `Accept: application/json`
     * on /profiles/me and /documents (verified live 2026-12-03), so
     * every read/delete call must send a wildcard Accept instead.
     */
    public function test_read_and_delete_requests_send_wildcard_accept(): void
    {
        $connection = $this->connection();

        Http::fake([
            'api.mendeley.com/*' => Http::response(['id' => 'doc-1', 'display_name' => 'Test User'], 200),
        ]);

        $client = $this->client($connection);

        $this->assertTrue($client->profile()->ok);
        $this->assertTrue($client->listDocuments(5)->ok);
        $this->assertTrue($client->getDocument('doc-1')->ok);
        $this->assertTrue($client->deleteDocument('doc-1')->ok);

        Http::assertSentCount(4);

        foreach (Http::recorded() as [$request]) {
            $this->assertSame('*/*', $request->header('Accept')[0] ?? null);
        }
    }

    public function test_delete_document_treats_empty_204_as_success(): void
    {
        $connection = $this->connection();

        Http::fake([
            'api.mendeley.com/documents/*' => Http::response('', 204),
        ]);

        $result = $this->client($connection)->deleteDocument('doc-1');

        $this->assertTrue($result->ok);
        $this->assertSame(204, $result->status);
    }

    public function test_unauthorized_without_refresh_token_is_unauthorized(): void
    {
        $connection = $this->connection(['refresh_token' => 'refresh-1']);

        Http::fake([
            'api.mendeley.com/profiles/me' => Http::response(['message' => 'Unauthorized'], 401),
        ]);

        // Force the 401 path without a usable refresh: blank the refresh token.
        $connection->update(['refresh_token' => null]);
        $connection->refresh();

        $result = $this->client($connection)->profile();

        $this->assertFalse($result->ok);
        $this->assertTrue($result->unauthorized);
    }

    public function test_401_refreshes_token_and_retries_once(): void
    {
        $connection = $this->connection();

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/oauth/token')) {
                return Http::response([
                    'access_token' => 'token-2',
                    'refresh_token' => 'refresh-2',
                    'expires_in' => 3600,
                ], 200);
            }

            $auth = $request->header('Authorization')[0] ?? '';

            if ($auth === 'Bearer token-1') {
                return Http::response(['message' => 'Unauthorized'], 401);
            }

            return Http::response(['id' => 'mendeley-user-1', 'display_name' => 'Test User'], 200);
        });

        $result = $this->client($connection)->profile();

        $this->assertTrue($result->ok);
        $this->assertSame('Test User', $result->data['display_name']);

        $connection->refresh();
        $this->assertSame('token-2', $connection->access_token);
        $this->assertSame('refresh-2', $connection->refresh_token);
        $this->assertNotNull($connection->token_expires_at);

        // One token refresh, two profile attempts (401, then the retry).
        $recorded = Http::recorded();
        $tokenCalls = $recorded->filter(fn ($pair) => str_contains($pair[0]->url(), '/oauth/token'));
        $profileCalls = $recorded->filter(fn ($pair) => str_contains($pair[0]->url(), '/profiles/me'));
        $this->assertCount(1, $tokenCalls);
        $this->assertCount(2, $profileCalls);
    }

    public function test_failed_refresh_marks_connection_unavailable(): void
    {
        $connection = $this->connection();

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/oauth/token')) {
                return Http::response(['error' => 'invalid_grant'], 400);
            }

            return Http::response(['message' => 'Unauthorized'], 401);
        });

        $result = $this->client($connection)->profile();

        $this->assertFalse($result->ok);
        $this->assertTrue($result->unauthorized);

        $connection->refresh();
        $this->assertSame('unavailable', $connection->status);
        $this->assertStringContainsString('Sesi Mendeley berakhir', (string) $connection->last_error);
    }

    public function test_expired_token_is_refreshed_proactively(): void
    {
        $connection = $this->connection(['token_expires_at' => now()->subHour()]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/oauth/token')) {
                return Http::response([
                    'access_token' => 'token-2',
                    'refresh_token' => 'refresh-2',
                    'expires_in' => 3600,
                ], 200);
            }

            return Http::response(['id' => 'mendeley-user-1', 'display_name' => 'Test User'], 200);
        });

        $result = $this->client($connection)->profile();

        $this->assertTrue($result->ok);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/profiles/me')
                && ($request->header('Authorization')[0] ?? '') === 'Bearer token-2';
        });
    }

    public function test_rate_limit_is_flagged(): void
    {
        $connection = $this->connection();

        Http::fake([
            'api.mendeley.com/documents*' => Http::response(['message' => 'Too many requests'], 429),
        ]);

        $result = $this->client($connection)->listDocuments();

        $this->assertFalse($result->ok);
        $this->assertTrue($result->rateLimited);
    }

    public function test_rate_limit_parses_retry_after_header(): void
    {
        $connection = $this->connection();

        Http::fake([
            'api.mendeley.com/documents*' => Http::response(
                ['message' => 'Too many requests'],
                429,
                ['Retry-After' => '120']
            ),
        ]);

        $result = $this->client($connection)->listDocuments();

        $this->assertTrue($result->rateLimited);
        $this->assertSame(120, $result->retryAfter);
    }

    public function test_list_files_returns_empty_and_one_file_arrays(): void
    {
        $connection = $this->connection();

        Http::fake([
            'api.mendeley.com/files?document_id=doc-empty' => Http::response([], 200),
            'api.mendeley.com/files?document_id=doc-one' => Http::response([
                ['id' => 'file-1', 'document_id' => 'doc-one', 'size' => 602],
            ], 200),
        ]);

        $empty = $this->client($connection)->listFiles('doc-empty');
        $this->assertTrue($empty->ok);
        $this->assertSame([], $empty->data);

        $one = $this->client($connection)->listFiles('doc-one');
        $this->assertTrue($one->ok);
        $this->assertCount(1, $one->data);
        $this->assertSame('file-1', $one->data[0]['id']);
    }

    public function test_upload_file_sends_raw_pdf_bytes_with_file_headers(): void
    {
        $connection = $this->connection();
        $bytes = "%PDF-1.4 test-bytes\n";
        $path = tempnam(sys_get_temp_dir(), 'upload-test-');
        file_put_contents($path, $bytes);

        Http::fake([
            'api.mendeley.com/files' => Http::response([
                'id' => 'file-9',
                'document_id' => 'doc-1',
                'mime_type' => 'application/pdf',
                'file_name' => 'survei-daring.pdf',
                'size' => strlen($bytes),
                'filehash' => 'deadbeef',
            ], 201),
        ]);

        try {
            $result = $this->client($connection)->uploadFile('doc-1', $path, 'survei-daring.pdf');
        } finally {
            @unlink($path);
        }

        $this->assertTrue($result->ok);
        $this->assertSame(201, $result->status);
        $this->assertSame('file-9', $result->data['id']);
        $this->assertSame(strlen($bytes), $result->data['size']);

        Http::assertSent(function ($request) use ($bytes) {
            return $request->method() === 'POST'
                && str_contains($request->url(), '/files')
                && ($request->header('Authorization')[0] ?? '') === 'Bearer token-1'
                && ($request->header('Accept')[0] ?? '') === '*/*'
                && ($request->header('Content-Type')[0] ?? '') === 'application/pdf'
                && ($request->header('Content-Disposition')[0] ?? '') === 'attachment; filename="survei-daring.pdf"'
                && ($request->header('Link')[0] ?? '') === '<https://api.mendeley.com/documents/doc-1>; rel="document"'
                && (int) ($request->header('Content-Length')[0] ?? 0) === strlen($bytes)
                && $request->body() === $bytes;
        });
    }

    public function test_upload_file_400_keeps_status_for_already_attached_adopt(): void
    {
        $connection = $this->connection();
        $path = tempnam(sys_get_temp_dir(), 'upload-test-');
        file_put_contents($path, '%PDF-1.4 x');

        Http::fake([
            'api.mendeley.com/files' => Http::response(['message' => 'A file is already attached to this document.'], 400),
        ]);

        try {
            $result = $this->client($connection)->uploadFile('doc-1', $path, 'paper.pdf');
        } finally {
            @unlink($path);
        }

        $this->assertFalse($result->ok);
        $this->assertSame(400, $result->status);
        $this->assertFalse($result->rateLimited);
    }

    public function test_upload_file_429_flags_rate_limit_with_retry_after(): void
    {
        $connection = $this->connection();
        $path = tempnam(sys_get_temp_dir(), 'upload-test-');
        file_put_contents($path, '%PDF-1.4 x');

        Http::fake([
            'api.mendeley.com/files' => Http::response(
                ['message' => 'Too many requests'],
                429,
                ['Retry-After' => '45']
            ),
        ]);

        try {
            $result = $this->client($connection)->uploadFile('doc-1', $path, 'paper.pdf');
        } finally {
            @unlink($path);
        }

        $this->assertFalse($result->ok);
        $this->assertTrue($result->rateLimited);
        $this->assertSame(45, $result->retryAfter);
    }

    public function test_upload_file_401_refreshes_token_and_retries_binary_call(): void
    {
        $connection = $this->connection();
        $path = tempnam(sys_get_temp_dir(), 'upload-test-');
        file_put_contents($path, '%PDF-1.4 x');

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/oauth/token')) {
                return Http::response([
                    'access_token' => 'token-2',
                    'refresh_token' => 'refresh-2',
                    'expires_in' => 3600,
                ], 200);
            }

            $auth = $request->header('Authorization')[0] ?? '';

            if ($auth === 'Bearer token-1') {
                return Http::response(['message' => 'Unauthorized'], 401);
            }

            return Http::response(['id' => 'file-2', 'size' => 11], 201);
        });

        try {
            $result = $this->client($connection)->uploadFile('doc-1', $path, 'paper.pdf');
        } finally {
            @unlink($path);
        }

        $this->assertTrue($result->ok);
        $this->assertSame('file-2', $result->data['id']);

        $connection->refresh();
        $this->assertSame('token-2', $connection->access_token);

        $fileCalls = Http::recorded()->filter(fn ($pair) => str_contains($pair[0]->url(), '/files'));
        $this->assertCount(2, $fileCalls);
    }
}
