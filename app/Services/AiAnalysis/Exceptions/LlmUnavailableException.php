<?php

namespace App\Services\AiAnalysis\Exceptions;

use RuntimeException;

/**
 * The LLM (or its local relay) cannot be reached or answered with an error.
 * Jobs translate this into a clear failed status, never a crash.
 */
class LlmUnavailableException extends RuntimeException
{
    public function __construct(string $message = 'LLM tidak tersedia, coba lagi nanti.', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** User-facing message, safe to show in the UI. */
    public function userMessage(): string
    {
        return $this->getMessage();
    }
}
