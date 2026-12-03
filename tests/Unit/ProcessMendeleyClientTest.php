<?php

namespace Tests\Unit;

use App\Services\Mendeley\ProcessMendeleyClient;
use Tests\TestCase;

/**
 * Exercises the Process/helper boundary with a stub helper script.
 * Never touches the real Mendeley API.
 */
class ProcessMendeleyClientTest extends TestCase
{
    private string $stubPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stubPath = sys_get_temp_dir().'/mendeley-stub-'.uniqid().'.py';
        $this->writeStub('ok');
    }

    protected function tearDown(): void
    {
        if (is_file($this->stubPath)) {
            unlink($this->stubPath);
        }

        parent::tearDown();
    }

    /**
     * (Re)writes the stub helper with the given canned behaviour baked in.
     * Env vars are not used: Symfony Process inherits $_SERVER, which
     * putenv() does not update, so a mode passed via putenv never arrives.
     */
    private function writeStub(string $mode): void
    {
        file_put_contents($this->stubPath, <<<PY
            import json, sys

            mode = "{$mode}"
            cmd = sys.argv[1] if len(sys.argv) > 1 else ""

            if mode == "bad_json":
                print("not json")
                sys.exit(0)

            if mode == "empty":
                sys.exit(0)

            if mode == "unauthorized":
                print(json.dumps({"status": 401, "error": {"message": "Unauthorized"}}))
                sys.exit(0)

            if mode == "rate_limited":
                print(json.dumps({"status": 429, "error": {"message": "Too many requests"}}))
                sys.exit(0)

            if cmd == "profile":
                print(json.dumps({"status": 200, "profile": {"id": "u1", "display_name": "Stub User", "email": "stub@example.org"}}))
            elif cmd == "documents":
                print(json.dumps({"status": 200, "count": 1, "documents": [{"id": "d1", "title": "Stub Paper"}]}))
            elif cmd == "add-document":
                print(json.dumps({"status": 201, "document": {"id": "d2", "title": "New"}}))
            elif cmd == "delete-document":
                print(json.dumps({"status": 200, "deleted": True, "id": sys.argv[3]}))
            else:
                print(json.dumps({"status": 404, "error": {"message": "not found"}}))
            PY);
    }

    private function client(): ProcessMendeleyClient
    {
        return new ProcessMendeleyClient($this->stubPath, 5);
    }

    public function test_profile_ok(): void
    {
        $result = $this->client()->profile();

        $this->assertTrue($result->ok);
        $this->assertSame(200, $result->status);
        $this->assertSame('Stub User', $result->data['display_name']);
    }

    public function test_list_documents_ok(): void
    {
        $result = $this->client()->listDocuments(10);

        $this->assertTrue($result->ok);
        $this->assertSame('d1', $result->data[0]['id']);
    }

    public function test_add_document_ok(): void
    {
        $result = $this->client()->addDocument(['title' => 'New', 'type' => 'journal']);

        $this->assertTrue($result->ok);
        $this->assertSame(201, $result->status);
        $this->assertSame('d2', $result->data['id']);
    }

    public function test_delete_document_ok(): void
    {
        $result = $this->client()->deleteDocument('d1');

        $this->assertTrue($result->ok);
        $this->assertSame(200, $result->status);
        $this->assertTrue($result->data['deleted']);
    }

    public function test_unauthorized_is_flagged(): void
    {
        $this->writeStub('unauthorized');

        $result = $this->client()->profile();

        $this->assertFalse($result->ok);
        $this->assertSame(401, $result->status);
        $this->assertTrue($result->unauthorized);
        $this->assertStringContainsString('ditolak', $result->error);
    }

    public function test_rate_limited_is_flagged(): void
    {
        $this->writeStub('rate_limited');

        $result = $this->client()->profile();

        $this->assertFalse($result->ok);
        $this->assertSame(429, $result->status);
        $this->assertTrue($result->rateLimited);
    }

    public function test_bad_json_is_unavailable(): void
    {
        $this->writeStub('bad_json');

        $result = $this->client()->profile();

        $this->assertFalse($result->ok);
        $this->assertNull($result->status);
        $this->assertStringContainsString('tidak memberikan jawaban', $result->error);
    }

    public function test_empty_output_is_unavailable(): void
    {
        $this->writeStub('empty');

        $result = $this->client()->profile();

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('tidak memberikan jawaban', $result->error);
    }

    public function test_missing_helper_is_unavailable(): void
    {
        $client = new ProcessMendeleyClient('/nonexistent/mendeley.py', 5);

        $result = $client->profile();

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('tidak ditemukan', $result->error);
    }
}
