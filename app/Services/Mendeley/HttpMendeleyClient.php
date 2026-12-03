<?php

namespace App\Services\Mendeley;

use App\Models\MendeleyConnection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Mendeley API client over plain HTTPS (Fase 10, in-app OAuth): calls
 * api.mendeley.com directly with the user's own access token from
 * their mendeley_connections row. The token is refreshed automatically
 * (proactively when expired, reactively once on 401) and the new
 * tokens are persisted on the row.
 *
 * API rules learned in Fase 8 (verified live, see PHASE8-STATE.md):
 * - Browser-like User-Agent (Cloudflare 1010 blocks generic agents).
 * - POST /documents needs the vendor media type
 *   application/vnd.mendeley-document.1+json as BOTH Content-Type and
 *   Accept; plain application/json is treated as a PDF upload and
 *   answered 400 "'Content-Disposition' header is required".
 * - The vendor Accept is per-resource: sent to /profiles/me it is
 *   answered 406. Worse, Mendeley also answers 406 to a plain
 *   `Accept: application/json` on /profiles/me AND /documents
 *   (verified live 2026-12-03 against api.mendeley.com): profile /
 *   list / get / delete therefore send a wildcard Accept header, and
 *   only POST /documents sends the vendor media type as both
 *   Content-Type and Accept. The earlier claim that profile/list/get
 *   use plain application/json was wrong and caused a live 406 on the
 *   dashboard status check.
 * - DELETE answers 204 with an empty body: that is success.
 * Never log a token.
 */
class HttpMendeleyClient implements MendeleyClientInterface
{
    private const BASE_URL = 'https://api.mendeley.com';

    private const DOCUMENT_MEDIA_TYPE = 'application/vnd.mendeley-document.1+json';

    public function __construct(
        private MendeleyConnection $connection,
        private readonly MendeleyOAuthClient $oauth,
        private readonly int $timeout = 30,
    ) {}

    public function profile(): MendeleyResult
    {
        $result = $this->request('GET', '/profiles/me');

        if (! $result->ok) {
            return $result;
        }

        return MendeleyResult::success($result->status, $result->data);
    }

    public function listDocuments(int $limit = 100): MendeleyResult
    {
        $result = $this->request('GET', '/documents?'.http_build_query([
            'limit' => max(1, $limit),
            'view' => 'all',
        ]));

        if (! $result->ok) {
            return $result;
        }

        return MendeleyResult::success($result->status, is_array($result->data) ? $result->data : []);
    }

    public function getDocument(string $id): MendeleyResult
    {
        $result = $this->request('GET', '/documents/'.rawurlencode($id));

        if (! $result->ok) {
            return $result;
        }

        return MendeleyResult::success($result->status, $result->data);
    }

    public function addDocument(array $payload): MendeleyResult
    {
        $body = [
            'title' => (string) ($payload['title'] ?? ''),
            'type' => (string) ($payload['type'] ?? 'journal'),
        ];

        if (! empty($payload['authors']) && is_array($payload['authors'])) {
            $authors = [];
            foreach ($payload['authors'] as $name) {
                $name = trim((string) $name);
                if ($name === '') {
                    continue;
                }
                $parts = preg_split('/\s+/', $name);
                $lastName = (string) array_pop($parts);
                $authors[] = [
                    'first_name' => implode(' ', $parts),
                    'last_name' => $lastName,
                ];
            }
            if ($authors !== []) {
                $body['authors'] = $authors;
            }
        }

        if (! empty($payload['year']) && is_numeric($payload['year'])) {
            $body['year'] = (int) $payload['year'];
        }

        if (! empty($payload['source']) && is_string($payload['source'])) {
            $body['source'] = $payload['source'];
        }

        if (! empty($payload['abstract']) && is_string($payload['abstract'])) {
            $body['abstract'] = $payload['abstract'];
        }

        $identifiers = [];
        if (! empty($payload['doi']) && is_string($payload['doi'])) {
            $identifiers['doi'] = $payload['doi'];
        }
        if ($identifiers !== []) {
            $body['identifiers'] = $identifiers;
        }

        $result = $this->request('POST', '/documents', $body, self::DOCUMENT_MEDIA_TYPE);

        if (! $result->ok) {
            return $result;
        }

        return MendeleyResult::success($result->status, $result->data);
    }

    public function deleteDocument(string $id): MendeleyResult
    {
        return $this->request('DELETE', '/documents/'.rawurlencode($id));
    }

    /**
     * One API call with automatic token refresh: proactively when the
     * stored token is expired, and once more after a 401. A failed
     * refresh marks the connection unavailable (the user must reconnect
     * via OAuth) and returns an unauthorized result.
     */
    private function request(string $method, string $path, ?array $body = null, ?string $mediaType = null): MendeleyResult
    {
        $this->ensureFreshToken();

        $result = $this->send($method, $path, $body, $mediaType);

        if ($result->unauthorized && $this->connection->refresh_token !== null) {
            if ($this->refreshTokens()) {
                return $this->send($method, $path, $body, $mediaType);
            }
        }

        return $result;
    }

    private function send(string $method, string $path, ?array $body, ?string $mediaType): MendeleyResult
    {
        $token = (string) $this->connection->access_token;

        if ($token === '') {
            return MendeleyResult::failure(null, 'Token Mendeley tidak tersedia. Hubungkan ulang Mendeley.', unauthorized: true);
        }

        $headers = [
            'Authorization' => 'Bearer '.$token,
            'User-Agent' => (string) config('mendeley.user_agent'),
            'Accept' => $mediaType ?? '*/*',
        ];

        try {
            $pending = Http::timeout($this->timeout)
                ->withHeaders($headers);

            $response = $body !== null
                ? $pending->withHeaders(['Content-Type' => $mediaType ?? 'application/json'])->send($method, self::BASE_URL.$path, ['json' => $body])
                : $pending->send($method, self::BASE_URL.$path);
        } catch (\Throwable $exception) {
            Log::warning('mendeley.http.failed', [
                'method' => $method,
                'path' => $path,
                'message' => $exception->getMessage(),
            ]);

            return MendeleyResult::failure(null, 'Mendeley tidak dapat dihubungi: '.$exception->getMessage());
        }

        $status = $response->status();

        if ($status === 204 || trim((string) $response->body()) === '') {
            return $status >= 200 && $status < 300
                ? MendeleyResult::success($status, [])
                : MendeleyResult::failure($status, "Mendeley mengembalikan status {$status}.");
        }

        $decoded = $response->json();

        if ($status >= 200 && $status < 300) {
            return MendeleyResult::success($status, is_array($decoded) ? $decoded : []);
        }

        $message = is_array($decoded) && isset($decoded['message']) && is_string($decoded['message'])
            ? $decoded['message']
            : null;

        return match (true) {
            $status === 401 => MendeleyResult::failure($status, 'Akses Mendeley ditolak (sesi berakhir). Hubungkan ulang Mendeley di pengaturan.', unauthorized: true),
            $status === 403 => MendeleyResult::failure($status, 'Mendeley menolak permintaan ini. Periksa izin aplikasi Mendeley.'),
            $status === 404 => MendeleyResult::failure($status, 'Dokumen tidak ditemukan di Mendeley.'),
            $status === 429 => MendeleyResult::failure($status, 'Batas laju Mendeley tercapai, coba lagi nanti.', rateLimited: true),
            default => MendeleyResult::failure($status, $message !== null && $message !== '' ? mb_substr($message, 0, 300) : "Mendeley mengembalikan status {$status}."),
        };
    }

    /** Refresh proactively when the stored token is already expired. */
    private function ensureFreshToken(): void
    {
        $expiresAt = $this->connection->token_expires_at;

        if ($expiresAt === null || $this->connection->refresh_token === null) {
            return;
        }

        // Still valid for more than a minute: no refresh needed.
        // (Do NOT use diffInSeconds() here: Carbon 3 returns a signed
        // difference, so a future expiry reads as a large negative
        // number and would refresh on every single call.)
        if ($expiresAt->greaterThan(now()->addSeconds(60))) {
            return;
        }

        $this->refreshTokens();
    }

    /**
     * Exchange the stored refresh token for new tokens and persist
     * them on the connection row. False when the refresh is rejected.
     */
    private function refreshTokens(): bool
    {
        $refreshToken = $this->connection->refresh_token;

        if ($refreshToken === null) {
            return false;
        }

        $tokens = $this->oauth->refreshToken($refreshToken);

        if ($tokens === null) {
            $this->connection->update([
                'status' => 'unavailable',
                'last_error' => 'Sesi Mendeley berakhir dan tidak dapat diperbarui. Hubungkan ulang Mendeley.',
            ]);
            $this->connection->refresh();

            Log::info('mendeley.oauth.refresh_failed', ['user_id' => $this->connection->user_id]);

            return false;
        }

        $this->connection->update([
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'] ?? $refreshToken,
            'token_expires_at' => $tokens['expires_in'] !== null
                ? now()->addSeconds($tokens['expires_in'])
                : null,
        ]);
        $this->connection->refresh();

        Log::info('mendeley.oauth.refreshed', ['user_id' => $this->connection->user_id]);

        return true;
    }
}
