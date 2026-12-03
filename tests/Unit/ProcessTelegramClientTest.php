<?php

namespace Tests\Unit;

use App\Services\Telegram\ProcessTelegramClient;
use Tests\TestCase;

class ProcessTelegramClientTest extends TestCase
{
    /** @var list<string> Temp stub files to remove after the test. */
    private array $stubs = [];

    protected function tearDown(): void
    {
        foreach ($this->stubs as $stub) {
            if (is_file($stub)) {
                unlink($stub);
            }
        }

        parent::tearDown();
    }

    /**
     * Write a stub helper with the behaviour baked into the file.
     * (Phase 8 lesson: env set via putenv() does NOT reach the child
     * process — the mode must be baked into the stub file itself.)
     */
    private function stubHelper(string $mode): string
    {
        $path = sys_get_temp_dir().'/telegram-stub-'.uniqid().'.py';

        $script = match ($mode) {
            'ok' => <<<'PY'
                import json, sys
                cmd = sys.argv[1]
                if cmd == "getMe":
                    print(json.dumps({"status": 200, "result": {"id": 9225338230, "first_name": "Ambatukam", "username": "amoeba_agentbot"}}))
                elif cmd == "getUpdates":
                    print(json.dumps({"status": 200, "updates": [{"update_id": 5, "message": {"text": "/start"}}]}))
                elif cmd == "sendMessage":
                    print(json.dumps({"status": 200, "message": {"message_id": 9, "chat": {"id": 1}}}))
                elif cmd == "deleteMessage":
                    print(json.dumps({"status": 200, "deleted": True}))
                else:
                    print(json.dumps({"status": 200, "result": True}))
                PY,
            'unauthorized' => <<<'PY'
                import json
                print(json.dumps({"status": 401, "error": "Unauthorized"}))
                PY,
            'rate_limited' => <<<'PY'
                import json
                print(json.dumps({"status": 429, "error": "Too Many Requests: retry after 30", "retry_after": 30}))
                PY,
            'bad_json' => <<<'PY'
                print("this is not json")
                PY,
            'empty' => <<<'PY'
                pass
                PY,
        };

        file_put_contents($path, $script);
        $this->stubs[] = $path;

        return $path;
    }

    public function test_get_me_returns_bot_identity(): void
    {
        $client = new ProcessTelegramClient($this->stubHelper('ok'));

        $result = $client->getMe();

        $this->assertTrue($result->ok);
        $this->assertSame(200, $result->status);
        $this->assertSame('amoeba_agentbot', $result->data['username']);
    }

    public function test_get_updates_returns_list(): void
    {
        $client = new ProcessTelegramClient($this->stubHelper('ok'));

        $result = $client->getUpdates(5);

        $this->assertTrue($result->ok);
        $this->assertSame(5, $result->data[0]['update_id']);
    }

    public function test_send_and_delete_message(): void
    {
        $client = new ProcessTelegramClient($this->stubHelper('ok'));

        $sent = $client->sendMessage('123', 'halo');
        $this->assertTrue($sent->ok);
        $this->assertSame(9, $sent->data['message_id']);

        $deleted = $client->deleteMessage('123', 9);
        $this->assertTrue($deleted->ok);
    }

    public function test_unauthorized_maps_to_flag(): void
    {
        $client = new ProcessTelegramClient($this->stubHelper('unauthorized'));

        $result = $client->getMe();

        $this->assertFalse($result->ok);
        $this->assertSame(401, $result->status);
        $this->assertTrue($result->unauthorized);
    }

    public function test_rate_limit_maps_to_flag_with_retry_after(): void
    {
        $client = new ProcessTelegramClient($this->stubHelper('rate_limited'));

        $result = $client->getMe();

        $this->assertFalse($result->ok);
        $this->assertSame(429, $result->status);
        $this->assertTrue($result->rateLimited);
        $this->assertSame(30, $result->retryAfter);
    }

    public function test_bad_json_and_empty_output_are_unavailable(): void
    {
        $bad = new ProcessTelegramClient($this->stubHelper('bad_json'));
        $result = $bad->getMe();
        $this->assertFalse($result->ok);
        $this->assertNull($result->status);

        $empty = new ProcessTelegramClient($this->stubHelper('empty'));
        $result = $empty->getMe();
        $this->assertFalse($result->ok);
        $this->assertNull($result->status);
    }

    public function test_missing_helper_is_unavailable(): void
    {
        $client = new ProcessTelegramClient('/tidak/ada/helper.py');

        $result = $client->getMe();

        $this->assertFalse($result->ok);
        $this->assertNull($result->status);
    }
}
