<?php

namespace App\Services\AcademicSearch\Exceptions;

use RuntimeException;

/**
 * Raised when an academic provider answers HTTP 429. It is deliberately kept
 * separate from generic failures so callers can surface "rate limited" to the
 * user instead of reporting a broken search.
 */
class ProviderRateLimitedException extends RuntimeException
{
    public function __construct(
        public readonly string $provider,
        public readonly int $retryAfter,
        ?string $detail = null,
    ) {
        $message = sprintf(
            'Batas laju API %s tercapai (HTTP 429).', $provider
        );

        if ($detail !== null && trim($detail) !== '') {
            $message .= ' '.trim($detail);
        }

        if ($retryAfter > 0) {
            $message .= sprintf(' Coba lagi dalam %d detik.', $retryAfter);
        }

        parent::__construct($message);
    }
}
