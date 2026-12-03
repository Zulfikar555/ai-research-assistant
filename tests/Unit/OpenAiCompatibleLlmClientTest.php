<?php

namespace Tests\Unit;

use App\Services\AiAnalysis\Exceptions\LlmRateLimitedException;
use App\Services\AiAnalysis\Exceptions\LlmUnavailableException;
use App\Services\AiAnalysis\OpenAiCompatibleLlmClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenAiCompatibleLlmClientTest extends TestCase
{
    private function client(): OpenAiCompatibleLlmClient
    {
        config()->set('ai.llm.base_url', 'http://127.0.0.1:20129/v1');
        config()->set('ai.llm.model', 'deepseek-v4.1-flash-free');
        config()->set('ai.llm.timeout', 10);
        config()->set('ai.llm.attempts', 2);

        return new OpenAiCompatibleLlmClient;
    }

    /** @return list<array{role: string, content: string}> */
    private function messages(): array
    {
        return [['role' => 'user', 'content' => 'Jawab OK.']];
    }

    public function test_success_returns_assistant_content(): void
    {
        Http::fake([
            '127.0.0.1:20129/*' => Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'OK']]],
            ], 200),
        ]);

        $this->assertSame('OK', $this->client()->chat($this->messages()));
    }

    public function test_no_authorization_header_is_sent(): void
    {
        Http::fake([
            '127.0.0.1:20129/*' => Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'OK']]],
            ], 200),
        ]);

        $this->client()->chat($this->messages());

        Http::assertSent(function (Request $request) {
            return ! $request->hasHeader('Authorization')
                && $request->data()['model'] === 'deepseek-v4.1-flash-free';
        });
    }

    public function test_429_throws_rate_limited_with_retry_after(): void
    {
        Http::fake([
            '127.0.0.1:20129/*' => Http::response(['error' => ['message' => 'slow down']], 429, ['Retry-After' => '45']),
        ]);

        try {
            $this->client()->chat($this->messages());
            $this->fail('LlmRateLimitedException diharapkan.');
        } catch (LlmRateLimitedException $exception) {
            $this->assertSame(45, $exception->retryAfter);
            $this->assertStringContainsString('Batas laju LLM', $exception->getMessage());
        }
    }

    public function test_500_retries_once_then_returns_content(): void
    {
        Http::fake([
            '127.0.0.1:20129/*' => Http::sequence()
                ->push(['error' => 'boom'], 500)
                ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'OK']]]], 200),
        ]);

        $this->assertSame('OK', $this->client()->chat($this->messages()));

        Http::assertSentCount(2);
    }

    public function test_500_twice_throws_unavailable(): void
    {
        Http::fake([
            '127.0.0.1:20129/*' => Http::response(['error' => 'boom'], 500),
        ]);

        $this->expectException(LlmUnavailableException::class);
        $this->expectExceptionMessage('LLM tidak tersedia');

        $this->client()->chat($this->messages());
    }

    public function test_connection_failure_throws_unavailable(): void
    {
        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
        });

        $this->expectException(LlmUnavailableException::class);
        $this->expectExceptionMessage('LLM tidak tersedia');

        $this->client()->chat($this->messages());
    }

    public function test_401_throws_unavailable(): void
    {
        Http::fake([
            '127.0.0.1:20129/*' => Http::response(['error' => 'unauthorized'], 401),
        ]);

        $this->expectException(LlmUnavailableException::class);

        $this->client()->chat($this->messages());
    }

    public function test_empty_content_throws_unavailable(): void
    {
        Http::fake([
            '127.0.0.1:20129/*' => Http::response(['choices' => []], 200),
        ]);

        $this->expectException(LlmUnavailableException::class);

        $this->client()->chat($this->messages());
    }

    public function test_bearer_header_is_sent_when_api_key_is_configured(): void
    {
        Http::fake([
            '127.0.0.1:20129/*' => Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'OK']]],
            ], 200),
        ]);

        config()->set('ai.llm.api_key', 'test-key-abc');

        $this->client()->chat($this->messages());

        Http::assertSent(function (Request $request) {
            return $request->hasHeader('Authorization', 'Bearer test-key-abc');
        });
    }

    public function test_no_authorization_header_when_api_key_is_empty(): void
    {
        Http::fake([
            '127.0.0.1:20129/*' => Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'OK']]],
            ], 200),
        ]);

        config()->set('ai.llm.api_key', '');

        $this->client()->chat($this->messages());

        Http::assertSent(function (Request $request) {
            return ! $request->hasHeader('Authorization');
        });
    }
}
