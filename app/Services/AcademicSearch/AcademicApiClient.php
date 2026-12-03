<?php

namespace App\Services\AcademicSearch;

use App\Services\AcademicSearch\Exceptions\ProviderRateLimitedException;
use App\Services\AcademicSearch\Exceptions\ProviderUnavailableException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Shared HTTP layer for every academic provider.
 *
 * Responsibilities:
 *  - per-provider throttle (minimum interval between requests, shared via cache)
 *  - bounded retries with exponential backoff for transient failures (5xx, connect)
 *  - 429 handling: honour Retry-After, never loop forever; raise ProviderRateLimitedException
 *  - response caching keyed by provider + url + query so repeated searches stay cheap
 *  - structured error logging for every failed attempt
 */
class AcademicApiClient
{
    public function get(string $provider, string $url, array $query = [], array $headers = []): array
    {
        $settings = (array) config("academic.providers.{$provider}", []);
        $store = $this->store();
        $cacheKey = $this->cacheKey($provider, $url, $query);
        $ttl = (int) config('academic.response_ttl', 3600);

        if ($ttl > 0) {
            $cached = $store->get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $attempts = max(1, (int) ($settings['attempts'] ?? 2));
        $timeout = (int) ($settings['timeout'] ?? 20);
        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $this->throttle($provider, (int) ($settings['interval_ms'] ?? 1000));

            try {
                $response = Http::acceptJson()
                    ->withHeaders($this->requestHeaders($provider, $headers))
                    ->timeout($timeout)
                    ->connectTimeout(min(10, $timeout))
                    ->get($url, $query);
            } catch (ConnectionException $exception) {
                $lastError = new ProviderUnavailableException(
                    $provider,
                    "Koneksi ke {$provider} gagal: ".$exception->getMessage()
                );
                $this->logFailure($provider, $attempt, $attempts, [
                    'reason' => 'connection',
                    'message' => $exception->getMessage(),
                ]);
                $this->backoff($attempt, $attempts);

                continue;
            }

            $status = $response->status();

            if ($status === 429) {
                $retryAfter = $this->retryAfter($response->header('Retry-After'));
                $detail = $this->rateLimitDetail($response->json());
                $error = new ProviderRateLimitedException($provider, $retryAfter, $detail);

                $this->logFailure($provider, $attempt, $attempts, [
                    'reason' => 'rate_limited',
                    'status' => 429,
                    'retry_after' => $retryAfter,
                    'detail' => $detail,
                ]);

                // Retry a 429 only when the provider asks for a short, sane wait.
                if ($attempt < $attempts && $retryAfter > 0 && $retryAfter <= 5) {
                    sleep($retryAfter);
                    $lastError = $error;

                    continue;
                }

                throw $error;
            }

            if ($status >= 500) {
                $lastError = new ProviderUnavailableException(
                    $provider,
                    "{$provider} mengembalikan HTTP {$status}.",
                    $status
                );
                $this->logFailure($provider, $attempt, $attempts, ['reason' => 'server_error', 'status' => $status]);
                $this->backoff($attempt, $attempts);

                continue;
            }

            if ($status >= 400) {
                $this->logFailure($provider, $attempt, $attempts, ['reason' => 'client_error', 'status' => $status]);

                throw new ProviderUnavailableException(
                    $provider,
                    "{$provider} menolak permintaan (HTTP {$status}).",
                    $status,
                    permanent: in_array($status, [400, 401, 403, 404], true)
                );
            }

            $body = $response->json();
            if (! is_array($body)) {
                throw new ProviderUnavailableException($provider, "Respons {$provider} bukan JSON yang valid.");
            }

            if ($ttl > 0) {
                $store->put($cacheKey, $body, $ttl);
            }

            return $body;
        }

        throw $lastError ?? new ProviderUnavailableException($provider, "Tidak ada respons dari {$provider}.");
    }

    /** @return array<string, string> */
    private function requestHeaders(string $provider, array $headers): array
    {
        $mailto = (string) config("academic.providers.{$provider}.mailto", '');
        $userAgent = (string) config('academic.user_agent', 'AI Research Assistant/1.0');

        if ($mailto !== '') {
            $userAgent .= " (mailto:{$mailto})";
        }

        return array_merge(['User-Agent' => $userAgent], $headers);
    }

    private function cacheKey(string $provider, string $url, array $query): string
    {
        ksort($query);

        return 'academic-response:'.$provider.':'.sha1($url.'?'.http_build_query($query));
    }

    private function store(): CacheRepository
    {
        return Cache::store(config('academic.cache_store'));
    }

    private function throttle(string $provider, int $intervalMs): void
    {
        if ($intervalMs <= 0) {
            return;
        }

        $key = 'academic-throttle:'.$provider;
        $last = (float) $this->store()->get($key, 0.0);
        $elapsedMs = (microtime(true) - $last) * 1000;

        if ($last > 0 && $elapsedMs < $intervalMs) {
            usleep((int) (($intervalMs - $elapsedMs) * 1000));
        }

        $this->store()->put($key, microtime(true), 120);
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

    private function rateLimitDetail(mixed $body): ?string
    {
        if (! is_array($body)) {
            return null;
        }

        foreach (['message', 'error', 'detail'] as $field) {
            if (isset($body[$field]) && is_string($body[$field]) && trim($body[$field]) !== '') {
                return mb_substr(trim($body[$field]), 0, 200);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $context */
    private function logFailure(string $provider, int $attempt, int $attempts, array $context): void
    {
        Log::warning('academic.provider.failure', array_merge([
            'provider' => $provider,
            'attempt' => $attempt,
            'attempts' => $attempts,
        ], $context));
    }
}
