<?php

namespace App\Services\Mendeley;

use App\Models\MendeleyConnection;
use App\Models\User;

/**
 * Resolves the right Mendeley API client for a user (Fase 10).
 *
 * - A user with an in-app OAuth connection (source 'oauth', tokens
 *   present) gets HttpMendeleyClient, which calls api.mendeley.com
 *   directly with their own token (and refreshes it).
 * - Everyone else gets the container's default client — the vault
 *   helper locally (ProcessMendeleyClient), or a fake in tests. This
 *   keeps the Fase 8 vault path and all existing tests working
 *   unchanged.
 */
class MendeleyClientFactory
{
    /** @param  callable(): MendeleyClientInterface  $defaultClient */
    public function __construct(
        private readonly MendeleyOAuthClient $oauth,
        private readonly mixed $defaultClient,
    ) {}

    public function forUser(User $user): MendeleyClientInterface
    {
        $connection = MendeleyConnection::where('user_id', $user->id)->first();

        if ($connection !== null
            && $connection->source === 'oauth'
            && $connection->status !== 'disconnected'
            && $connection->access_token !== null
        ) {
            return new HttpMendeleyClient(
                $connection,
                $this->oauth,
                (int) config('mendeley.timeout', 30)
            );
        }

        return ($this->defaultClient)();
    }
}
