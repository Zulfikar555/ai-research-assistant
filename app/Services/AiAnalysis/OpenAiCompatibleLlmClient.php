<?php

namespace App\Services\AiAnalysis;

use App\Services\AiAnalysis\Exceptions\LlmRateLimitedException;
use App\Services\AiAnalysis\Exceptions\LlmUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * OpenAI-compatible chat-completions client (POST {base_url}/chat/completions).
 *
 * Authentication: locally the relay mints a fresh surrogate credential
 * per request, so no Authorization header is sent. On a public
 * deployment (EthioDeploy) there is no relay: when LLM_API_KEY is
 * configured, it is sent as a Bearer token instead. The key is never
 * logged.
 *
 * Failure behaviour:
 *  - 429 → LlmRateLimitedException (Retry-After honoured, never retried here)
 *  - 5xx / connection failure → one bounded retry with backoff, then
 *    LlmUnavailableException with a clear user-facing message
 *  - other 4xx / unusable body → LlmUnavailableException
 */
class OpenAiCompatibleLlmClient implements LlmClient
{
    public function chat(array $messages, array $options = []): string
    {
        $baseUrl = rtrim((string) config('ai.llm.base_url', 'http://127.0.0.1:20129/v1'), '/');
        $model = (string) config('ai.llm.model', 'deepseek-v4.1-flash-free');
        $apiKey = (string) config('ai.llm.api_key', '');
        $timeout = (int) config('ai.llm.timeout', 180);
        $attempts = max(1, (int) config('ai.llm.attempts', 2));
        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $request = Http::acceptJson()
                    ->timeout($timeout)
                    ->connectTimeout(min(10, $timeout));

                // Env-direct mode (public deployment): Bearer token.
                // Locally the key is empty and the relay authenticates.
                if ($apiKey !== '') {
                    $request = $request->withToken($apiKey);
                }

                $response = $request->post($baseUrl.'/chat/completions', [
                        'model' => $model,
                        'messages' => $messages,
                        'temperature' => (float) config('ai.llm.temperature', 0.2),
                        'max_tokens' => (int) ($options['max_tokens'] ?? config('ai.llm.max_tokens', 4096)),
                    ]);
            } catch (ConnectionException $exception) {
                $lastError = new LlmUnavailableException('LLM tidak tersedia, coba lagi nanti.', $exception);
                Log::warning('ai.llm.failure', [
                    'attempt' => $attempt, 'attempts' => $attempts,
                    'reason' => 'connection', 'message' => $exception->getMessage(),
                ]);
                $this->backoff($attempt, $attempts);

                continue;
            }

            $status = $response->status();

            if ($status === 429) {
                $retryAfter = $this->retryAfter($response->header('Retry-After'));
                Log::warning('ai.llm.rate_limited', [
                    'attempt' => $attempt, 'retry_after' => $retryAfter,
                ]);

                throw new LlmRateLimitedException($retryAfter, $this->errorDetail($response->json()));
            }

            if ($status >= 500) {
                $lastError = new LlmUnavailableException('LLM tidak tersedia, coba lagi nanti.');
                Log::warning('ai.llm.failure', [
                    'attempt' => $attempt, 'attempts' => $attempts,
                    'reason' => 'server_error', 'status' => $status,
                ]);
                $this->backoff($attempt, $attempts);

                continue;
            }

            if ($status >= 400) {
                Log::warning('ai.llm.failure', [
                    'attempt' => $attempt, 'reason' => 'client_error', 'status' => $status,
                ]);

                throw new LlmUnavailableException('LLM menolak permintaan (HTTP '.$status.'), coba lagi nanti.');
            }

            $body = $response->json();
            $content = $body['choices'][0]['message']['content'] ?? null;

            if (! is_string($content) || trim($content) === '') {
                Log::warning('ai.llm.failure', ['attempt' => $attempt, 'reason' => 'empty_content']);

                throw new LlmUnavailableException('LLM mengembalikan jawaban kosong, coba lagi nanti.');
            }

            return $content;
        }

        throw $lastError ?? new LlmUnavailableException('LLM tidak tersedia, coba lagi nanti.');
    }

    private function backoff(int $attempt, int $attempts): void
    {
        if ($attempt >= $attempts) {
            return;
        }

        usleep((int) (min(8, 2 ** $attempt) * 1_000_000));
    }

    private function retryAfter(?string $value): int
    {
        if ($value === null || trim($value) === '') {
            return 0;
        }

        $value = trim($value);

        if (is_numeric($value)) {
            return max(0, min(300, (int) ceil((float) $value)));
        }

        if (($timestamp = strtotime($value)) !== false) {
            return max(0, min(300, $timestamp - time()));
        }

        return 0;
    }

    private function errorDetail(mixed $body): ?string
    {
        if (! is_array($body)) {
            return null;
        }

        $error = $body['error'] ?? null;
        if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
            return mb_substr(trim($error['message']), 0, 200);
        }

        foreach (['message', 'detail'] as $field) {
            if (isset($body[$field]) && is_string($body[$field]) && trim($body[$field]) !== '') {
                return mb_substr(trim($body[$field]), 0, 200);
            }
        }

        return null;
    }
}
