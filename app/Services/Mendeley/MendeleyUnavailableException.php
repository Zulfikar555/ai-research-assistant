<?php

namespace App\Services\Mendeley;

use RuntimeException;

/** Mendeley is unreachable, unauthorized, or locally disconnected. Never a crash. */
class MendeleyUnavailableException extends RuntimeException
{
    public function __construct(string $message = 'Mendeley tidak tersedia saat ini.', public readonly bool $rateLimited = false)
    {
        parent::__construct($message);
    }
}
