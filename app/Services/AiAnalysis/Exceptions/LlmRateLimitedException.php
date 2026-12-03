<?php

namespace App\Services\AiAnalysis\Exceptions;

use RuntimeException;

/**
 * The LLM provider answered HTTP 429. The job releases the work back to
 * the queue instead of retrying in a loop; after the attempts are spent
 * the analysis fails with a clear rate-limit message.
 */
class LlmRateLimitedException extends RuntimeException
{
    public function __construct(
        public readonly int $retryAfter = 0,
        ?string $detail = null,
        ?\Throwable $previous = null,
    ) {
        $message = 'Batas laju LLM tercapai'
            .($detail !== null && trim($detail) !== '' ? ': '.$detail : '')
            .($retryAfter > 0 ? " Coba lagi dalam {$retryAfter} detik." : ' Coba lagi nanti.');

        parent::__construct($message, 0, $previous);
    }
}
