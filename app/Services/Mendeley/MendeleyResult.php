<?php

namespace App\Services\Mendeley;

/**
 * One Mendeley API call result. Failures are values, never exceptions —
 * the caller (service / job) decides how to record them. Only a
 * programming error (bad helper path type, etc.) throws.
 */
final readonly class MendeleyResult
{
    public function __construct(
        public bool $ok,
        public ?int $status = null,
        public mixed $data = null,
        public ?string $error = null,
        public bool $rateLimited = false,
        public bool $unauthorized = false,
        public ?int $retryAfter = null,
    ) {}

    public static function success(?int $status, mixed $data): self
    {
        return new self(ok: true, status: $status, data: $data);
    }

    public static function failure(?int $status, ?string $error, bool $rateLimited = false, bool $unauthorized = false, ?int $retryAfter = null): self
    {
        return new self(
            ok: false,
            status: $status,
            error: $error ?? 'Mendeley tidak dapat dihubungi.',
            rateLimited: $rateLimited,
            unauthorized: $unauthorized,
            retryAfter: $retryAfter,
        );
    }
}
