<?php

namespace App\Services\Mendeley;

use RuntimeException;

/** Mendeley answered 429. The job releases the work back to the queue. */
class MendeleyRateLimitedException extends RuntimeException
{
    public function __construct(string $message = 'Batas laju Mendeley tercapai, coba lagi nanti.', public readonly int $retryAfter = 60)
    {
        parent::__construct($message);
    }
}
