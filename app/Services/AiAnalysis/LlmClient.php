<?php

namespace App\Services\AiAnalysis;

use App\Services\AiAnalysis\Exceptions\LlmRateLimitedException;
use App\Services\AiAnalysis\Exceptions\LlmUnavailableException;

/**
 * Swappable LLM provider. Implementations speak to an OpenAI-compatible
 * chat-completions endpoint; the local relay (or any other endpoint) is
 * responsible for authentication, so no key ever lives in this codebase.
 */
interface LlmClient
{
    /**
     * Send chat messages and return the assistant's raw text reply.
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @param  array<string, mixed>  $options  e.g. ['max_tokens' => 3000]
     *
     * @throws LlmRateLimitedException  on HTTP 429
     * @throws LlmUnavailableException  when the provider cannot be reached,
     *                                   answers an error, or returns unusable output
     */
    public function chat(array $messages, array $options = []): string;
}
