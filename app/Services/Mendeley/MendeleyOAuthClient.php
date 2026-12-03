<?php

namespace App\Services\Mendeley;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * In-app Mendeley OAuth (Fase 10): Authorization Code flow for the
 * app's own Mendeley app credential (MENDELEY_CLIENT_ID/SECRET from
 * env). Each user authorizes their own Mendeley account; tokens are
 * stored encrypted per user in mendeley_connections and refreshed
 * automatically by HttpMendeleyClient.
 *
 * Token endpoint auth is client_secret_post (client_id + client_secret
 * in the POST body) — the same method the vault connector uses. The
 * secret is sent only to api.mendeley.com and is never logged.
 */
class MendeleyOAuthClient
{
    /** Scope accepted by Mendeley: granular scopes are rejected (invalid_scope); only 'all' works. */
    public const SCOPE = 'all';

    public function __construct(
        private readonly int $timeout = 30,
    ) {}

    /** True when the app's own Mendeley app credential is configured. */
    public function isConfigured(): bool
    {
        return (string) config('mendeley.client_id', '') !== ''
            && (string) config('mendeley.client_secret', '') !== '';
    }

    /** Redirect URI registered on the Mendeley app: APP_URL + /mendeley/callback. */
    public function redirectUri(): string
    {
        return route('mendeley.callback');
    }

    /** Authorization URL the user is sent to (state is checked on callback). */
    public function authorizeUrl(string $state): string
    {
        return (string) config('mendeley.authorize_url', 'https://api.mendeley.com/oauth/authorize')
            .'?'.http_build_query([
                'client_id' => (string) config('mendeley.client_id', ''),
                'redirect_uri' => $this->redirectUri(),
                'response_type' => 'code',
                'scope' => self::SCOPE,
                'state' => $state,
            ]);
    }

    /**
     * Exchange an authorization code for tokens.
     *
     * @return array{access_token: string, refresh_token: string|null, expires_in: int|null, token_type: string|null}|null null on any failure
     */
    public function exchangeCode(string $code): ?array
    {
        return $this->requestToken([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
        ]);
    }

    /**
     * Refresh an access token.
     *
     * @return array{access_token: string, refresh_token: string|null, expires_in: int|null, token_type: string|null}|null null when the refresh is rejected
     */
    public function refreshToken(string $refreshToken): ?array
    {
        return $this->requestToken([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);
    }

    /** @param  array<string, string>  $params @return array{access_token: string, refresh_token: string|null, expires_in: int|null, token_type: string|null}|null */
    private function requestToken(array $params): ?array
    {
        try {
            $response = Http::timeout($this->timeout)
                ->withHeaders(['User-Agent' => (string) config('mendeley.user_agent')])
                ->asForm()
                ->post((string) config('mendeley.token_url', 'https://api.mendeley.com/oauth/token'), array_merge($params, [
                    'client_id' => (string) config('mendeley.client_id', ''),
                    'client_secret' => (string) config('mendeley.client_secret', ''),
                ]));
        } catch (\Throwable $exception) {
            Log::warning('mendeley.oauth.token_request_failed', [
                'grant_type' => $params['grant_type'] ?? null,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('mendeley.oauth.token_rejected', [
                'grant_type' => $params['grant_type'] ?? null,
                'status' => $response->status(),
            ]);

            return null;
        }

        $body = $response->json();

        if (! is_array($body) || empty($body['access_token']) || ! is_string($body['access_token'])) {
            Log::warning('mendeley.oauth.token_malformed', [
                'grant_type' => $params['grant_type'] ?? null,
            ]);

            return null;
        }

        return [
            'access_token' => $body['access_token'],
            'refresh_token' => isset($body['refresh_token']) && is_string($body['refresh_token']) ? $body['refresh_token'] : null,
            'expires_in' => isset($body['expires_in']) && is_numeric($body['expires_in']) ? (int) $body['expires_in'] : null,
            'token_type' => isset($body['token_type']) && is_string($body['token_type']) ? $body['token_type'] : null,
        ];
    }
}
