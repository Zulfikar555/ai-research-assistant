<?php

namespace Tests\Support;

use App\Services\AiAnalysis\Exceptions\LlmRateLimitedException;
use App\Services\AiAnalysis\Exceptions\LlmUnavailableException;
use App\Services\AiAnalysis\LlmClient;

/**
 * Test double for LlmClient. The fake answers from a scripted queue:
 * each entry is either a raw reply string or an exception to throw.
 * Calls are counted so tests can assert retry behaviour.
 */
class FakeLlmClient implements LlmClient
{
    /** @var list<string|\Throwable> */
    public array $script = [];

    public int $calls = 0;

    /** @var list<array{role: string, content: string}> */
    public array $lastMessages = [];

    public function __construct(array $script = [])
    {
        $this->script = $script;
    }

    public function chat(array $messages, array $options = []): string
    {
        $this->calls++;
        $this->lastMessages = $messages;

        $next = array_shift($this->script);

        if ($next instanceof \Throwable) {
            throw $next;
        }

        if (is_string($next)) {
            return $next;
        }

        throw new LlmUnavailableException('FakeLlmClient kehabisan skrip jawaban.');
    }

    public static function rateLimited(int $retryAfter = 1): LlmRateLimitedException
    {
        return new LlmRateLimitedException($retryAfter);
    }

    public static function unavailable(): LlmUnavailableException
    {
        return new LlmUnavailableException('LLM tidak tersedia, coba lagi nanti.');
    }
}
