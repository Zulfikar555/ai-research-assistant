<?php

namespace Tests\Unit;

use App\Services\Telegram\HttpTelegramClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Env-direct Telegram client (EthioDeploy). All calls are mocked HTTP —
 * no real Telegram API call is made. The token used here is fake.
 */
class HttpTelegramClientTest extends TestCase
{
    private function client(): HttpTelegramClient
    {
        return new HttpTelegramClient('test-token-xyz', 10);
    }

    public function test_get_me_returns_bot_identity(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['id' => 9225338230, 'first_name' => 'Ambatukam', 'username' => 'amoeba_agentbot'],
            ], 200),
        ]);

        $result = $this->client()->getMe();

        $this->assertTrue($result->ok);
        $this->assertSame('amoeba_agentbot', $result->data['username']);
    }

    public function test_send_message_posts_chat_id_and_text(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['message_id' => 7, 'text' => 'Halo'],
            ], 200),
        ]);

        $result = $this->client()->sendMessage('6556433767', 'Halo');

        $this->assertTrue($result->ok);
        $this->assertSame(7, $result->data['message_id']);

        Http::assertSent(function (Request $request) {
            return $request->data()['chat_id'] === '6556433767'
                && $request->data()['text'] === 'Halo';
        });
    }

    public function test_get_updates_returns_list(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => [['update_id' => 1, 'message' => ['text' => '/start']]],
            ], 200),
        ]);

        $result = $this->client()->getUpdates(1);

        $this->assertTrue($result->ok);
        $this->assertCount(1, $result->data);
    }

    public function test_401_returns_unauthorized_failure(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => false, 'error_code' => 401, 'description' => 'Unauthorized',
            ], 401),
        ]);

        $result = $this->client()->getMe();

        $this->assertFalse($result->ok);
        $this->assertTrue($result->unauthorized);
        $this->assertStringContainsString('Token bot', $result->error ?? '');
    }

    public function test_404_returns_failure(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => false, 'error_code' => 404, 'description' => 'Not Found',
            ], 404),
        ]);

        $result = $this->client()->getMe();

        $this->assertFalse($result->ok);
        $this->assertSame(404, $result->status);
    }

    public function test_429_returns_rate_limited_with_retry_after(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests',
                'parameters' => ['retry_after' => 30],
            ], 429),
        ]);

        $result = $this->client()->sendMessage('6556433767', 'Halo');

        $this->assertFalse($result->ok);
        $this->assertTrue($result->rateLimited);
        $this->assertSame(30, $result->retryAfter);
    }

    public function test_500_returns_failure_with_description(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => false, 'description' => 'Internal Server Error',
            ], 500),
        ]);

        $result = $this->client()->getMe();

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('Internal Server Error', $result->error ?? '');
    }

    public function test_set_webhook_posts_url_and_secret(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $result = $this->client()->setWebhook(
            'https://demo.ethiodeploy.app/telegram/webhook',
            'secret-123',
            true
        );

        $this->assertTrue($result->ok);

        Http::assertSent(function (Request $request) {
            $data = $request->data();

            return $data['url'] === 'https://demo.ethiodeploy.app/telegram/webhook'
                && $data['secret_token'] === 'secret-123'
                && ($data['drop_pending_updates'] ?? false) === true;
        });
    }

    public function test_delete_webhook_returns_success(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => true], 200),
        ]);

        $this->assertTrue($this->client()->deleteWebhook(true)->ok);
    }

    public function test_get_webhook_info_returns_data(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response([
                'ok' => true,
                'result' => ['url' => 'https://demo.ethiodeploy.app/telegram/webhook', 'pending_update_count' => 0],
            ], 200),
        ]);

        $result = $this->client()->getWebhookInfo();

        $this->assertTrue($result->ok);
        $this->assertSame('https://demo.ethiodeploy.app/telegram/webhook', $result->data['url']);
    }
}
