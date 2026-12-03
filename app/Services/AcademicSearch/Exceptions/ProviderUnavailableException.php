<?php

namespace App\Services\AcademicSearch\Exceptions;

use RuntimeException;

/**
 * Raised for provider errors that are not rate limiting: connection failures,
 * 5xx responses after retries, malformed payloads and permanent 4xx answers.
 */
class ProviderUnavailableException extends RuntimeException
{
    public function __construct(
        public readonly string $provider,
        string $message,
        public readonly ?int $status = null,
        public readonly bool $permanent = false,
    ) {
        parent::__construct($message);
    }
}
