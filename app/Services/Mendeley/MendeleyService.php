<?php

namespace App\Services\Mendeley;

use App\Models\MendeleyConnection;
use App\Models\MendeleySyncLog;
use App\Models\Paper;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Mendeley business logic (Fase 8).
 *
 * Vault adaptation of SPEC's "MENDELEY OAUTH": the Laravel app never
 * performs an OAuth dance and never stores tokens. The vault holds the
 * credential (custom.mendeley); this service only asks the client for
 * live data and records a LOCAL connection row (status + cached profile).
 * "Disconnect" is a local disable — it never revokes the vault
 * credential; revoking happens in Muse settings. When Mendeley is
 * unreachable or unauthorized the service fails honestly and the UI
 * falls back to the existing RIS/BibTeX export.
 */
class MendeleyService
{
    /**
     * Message used whenever Mendeley is not configured on this
     * deployment (no helper script — e.g. the hosted environment).
     * Points at the RIS/BibTeX export fallback, which always works.
     */
    public const NOT_CONFIGURED_MESSAGE = 'Mendeley tidak dikonfigurasi di deployment ini — sinkronisasi Mendeley hanya berjalan di lingkungan lokal. Gunakan ekspor RIS/BibTeX dari halaman jurnal tersimpan.';

    public function __construct(
        private readonly MendeleyClientInterface $client,
    ) {}

    /** True only when the helper script exists on this deployment. */
    public function isConfigured(): bool
    {
        $path = (string) config('mendeley.helper_path', '');

        return $path !== '' && is_file($path);
    }

    /**
     * Summary for the dashboard/settings UI. A live profile call runs at
     * most once per status_cache_ttl seconds; a locally disconnected
     * connection is never probed until the user reconnects.
     *
     * @return array{status: string, profile_name: string|null, profile_email: string|null, library_count: int, last_error: string|null, connected_at: string|null, last_sync_at: string|null, checked_at: string|null}
     */
    public function statusSummary(User $user, bool $fresh = false): array
    {
        // Hosted deployment without the helper: report the state
        // without touching the database or calling anything.
        if (! $this->isConfigured()) {
            return [
                'status' => 'not_configured',
                'profile_name' => null,
                'profile_email' => null,
                'library_count' => 0,
                'last_error' => self::NOT_CONFIGURED_MESSAGE,
                'connected_at' => null,
                'last_sync_at' => null,
                'checked_at' => now()->toDateTimeString(),
            ];
        }

        $connection = MendeleyConnection::firstOrCreate(
            ['user_id' => $user->id],
            ['status' => 'disconnected']
        );

        if ($connection->status === 'disconnected') {
            return $this->summaryFrom($connection, checkedAt: null);
        }

        $cacheKey = "mendeley:status:{$user->id}";

        if ($fresh) {
            Cache::forget($cacheKey);
        }

        return Cache::remember(
            $cacheKey,
            (int) config('mendeley.status_cache_ttl', 600),
            fn () => $this->refreshFromLive($connection)
        );
    }

    /** Force a live check, bypassing the cache (also the reconnect path). */
    public function refreshStatus(User $user): array
    {
        return $this->statusSummary($user, fresh: true);
    }

    /** Local gate: row exists and status is connected. No live call. */
    public function isConnected(User $user): bool
    {
        return MendeleyConnection::where('user_id', $user->id)
            ->where('status', 'connected')
            ->exists();
    }

    /**
     * Local disable only. The vault credential is NOT revoked and the
     * Mendeley app is NOT touched — sync simply stops until reconnect.
     */
    public function disconnect(User $user): MendeleyConnection
    {
        $connection = MendeleyConnection::firstOrCreate(
            ['user_id' => $user->id],
            ['status' => 'disconnected']
        );

        $connection->update([
            'status' => 'disconnected',
            'last_error' => null,
        ]);

        Cache::forget("mendeley:status:{$user->id}");

        Log::info('mendeley.disconnected', ['user_id' => $user->id]);

        return $connection->fresh();
    }

    /** Re-enable after a local disconnect: live-check the vault credential. */
    public function reconnect(User $user): array
    {
        $connection = MendeleyConnection::firstOrCreate(
            ['user_id' => $user->id],
            ['status' => 'disconnected']
        );

        // Move out of the disconnected state so the live check runs.
        $connection->update(['status' => 'unavailable', 'last_error' => null]);

        return $this->refreshStatus($user);
    }

    /**
     * Save one saved paper to Mendeley. Idempotent: a row that already
     * has a Mendeley document id is returned as-is, and the same paper
     * saved in another project reuses that id instead of creating a
     * duplicate document in Mendeley.
     *
     * @return array{already_saved: bool, mendeley_document_id: string}
     *
     * @throws MendeleyUnavailableException|MendeleyRateLimitedException
     */
    public function savePaper(SavedPaper $saved): array
    {
        $user = $saved->project->user;

        $this->requireConnected($user);

        if ($saved->mendeley_document_id !== null) {
            return [
                'already_saved' => true,
                'mendeley_document_id' => $saved->mendeley_document_id,
            ];
        }

        $reused = SavedPaper::where('paper_id', $saved->paper_id)
            ->whereNotNull('mendeley_document_id')
            ->first();

        if ($reused !== null) {
            $saved->update(['mendeley_document_id' => $reused->mendeley_document_id]);

            return [
                'already_saved' => true,
                'mendeley_document_id' => $reused->mendeley_document_id,
            ];
        }

        $paper = $saved->paper;

        if (trim((string) $paper->title) === '') {
            throw new MendeleyUnavailableException('Paper ini tidak punya judul yang bisa disimpan ke Mendeley.');
        }

        $result = $this->client->addDocument([
            'title' => $paper->title,
            'type' => 'journal',
            'doi' => $paper->doi,
        ]);

        if ($result->rateLimited) {
            throw new MendeleyRateLimitedException();
        }

        if (! $result->ok || ! is_array($result->data) || empty($result->data['id'])) {
            $this->finishSyncLog(
                $user,
                $saved->project_id,
                $saved->id,
                'export',
                'failed',
                message: $result->error ?? 'Mendeley tidak dapat menyimpan paper ini.'
            );

            throw new MendeleyUnavailableException(
                $result->error ?? 'Mendeley tidak dapat menyimpan paper ini.'
            );
        }

        $documentId = (string) $result->data['id'];
        $saved->update(['mendeley_document_id' => $documentId]);

        $this->finishSyncLog(
            $user,
            $saved->project_id,
            $saved->id,
            'export',
            'done',
            importedCount: 1,
            message: "Tersimpan ke Mendeley ({$documentId})."
        );

        $this->touchSync($user);

        return ['already_saved' => false, 'mendeley_document_id' => $documentId];
    }

    /**
     * Mark a pending export log done when the paper turned out to be
     * already saved (e.g. a duplicate dispatch raced the first one).
     */
    public function markExportDone(SavedPaper $saved): void
    {
        if ($saved->mendeley_document_id === null) {
            return;
        }

        $this->finishSyncLog(
            $saved->project->user,
            $saved->project_id,
            $saved->id,
            'export',
            'done',
            importedCount: 1,
            message: "Tersimpan ke Mendeley ({$saved->mendeley_document_id})."
        );
    }

    /** Create a 'running' log at dispatch time; the job finishes it. */
    public function startSyncLog(
        User $user,
        ?int $projectId,
        ?int $savedPaperId,
        string $direction,
    ): MendeleySyncLog {
        return MendeleySyncLog::create([
            'user_id' => $user->id,
            'project_id' => $projectId,
            'saved_paper_id' => $savedPaperId,
            'direction' => $direction,
            'status' => 'running',
            'imported_count' => 0,
            'skipped_count' => 0,
            'failed_count' => 0,
            'message' => null,
        ]);
    }

    /**
     * Import library documents into one project's workspace. Dedupe uses
     * the same rules as Phase 4 (DOI first, then title_key + year).
     *
     * @return array{imported: int, skipped: int, failed: int}
     *
     * @throws MendeleyUnavailableException|MendeleyRateLimitedException
     */
    public function importDocuments(ResearchProject $project, int $limit = 100): array
    {
        $user = $project->user;

        $this->requireConnected($user);

        $result = $this->client->listDocuments($limit);

        if ($result->rateLimited) {
            throw new MendeleyRateLimitedException();
        }

        if (! $result->ok || ! is_array($result->data)) {
            $this->finishSyncLog(
                $user,
                $project->id,
                null,
                'import',
                'failed',
                message: $result->error ?? 'Mendeley tidak dapat dihubungi.'
            );

            throw new MendeleyUnavailableException(
                $result->error ?? 'Mendeley tidak dapat dihubungi.'
            );
        }

        $documents = $result->data;
        $imported = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($documents as $raw) {
            try {
                $normalized = $this->normalizeDocument($raw);

                if ($normalized === null) {
                    $failed++;

                    continue;
                }

                $paper = Paper::findOrCreateFromNormalized($normalized);

                $saved = $project->savedPapers()->firstOrCreate(
                    ['paper_id' => $paper->id],
                    ['notes' => null]
                );

                // Remember the Mendeley id so a later "Save to Mendeley"
                // on this row is a no-op instead of a duplicate.
                if ($saved->mendeley_document_id === null && isset($raw['id'])) {
                    $saved->update(['mendeley_document_id' => (string) $raw['id']]);
                }

                if ($saved->wasRecentlyCreated) {
                    $imported++;
                } else {
                    $skipped++;
                }
            } catch (\Throwable $exception) {
                report($exception);
                $failed++;
            }
        }

        $status = $failed === 0 ? 'done' : 'partial';

        $this->finishSyncLog(
            $user,
            $project->id,
            null,
            'import',
            $status,
            importedCount: $imported,
            skippedCount: $skipped,
            failedCount: $failed,
            message: "Impor Mendeley: {$imported} baru, {$skipped} sudah ada, {$failed} gagal."
        );

        $this->touchSync($user, count($documents));

        return ['imported' => $imported, 'skipped' => $skipped, 'failed' => $failed];
    }

    /** @param  array<string, mixed>  $raw */
    private function normalizeDocument(array $raw): ?array
    {
        $title = trim((string) ($raw['title'] ?? ''));

        if ($title === '') {
            return null;
        }

        $authors = [];
        foreach ((array) ($raw['authors'] ?? []) as $author) {
            if (! is_array($author)) {
                continue;
            }
            $name = trim(
                trim((string) ($author['first_name'] ?? '')).' '.trim((string) ($author['last_name'] ?? ''))
            );
            if ($name !== '') {
                $authors[] = $name;
            }
        }

        $identifiers = is_array($raw['identifiers'] ?? null) ? $raw['identifiers'] : [];

        return [
            'title' => $title,
            'authors' => $authors,
            'year' => isset($raw['year']) && is_numeric($raw['year']) ? (int) $raw['year'] : null,
            'doi' => isset($identifiers['doi']) && is_string($identifiers['doi']) ? $identifiers['doi'] : null,
            'type' => 'journal',
            'source' => isset($raw['source']) && is_string($raw['source']) ? $raw['source'] : null,
            'publisher' => isset($raw['publisher']) && is_string($raw['publisher']) ? $raw['publisher'] : null,
            'abstract' => isset($raw['abstract']) && is_string($raw['abstract']) ? $raw['abstract'] : null,
            'url' => null,
            'pdf_url' => null,
            'pdf_status' => 'unavailable',
            'open_access' => false,
            'provider' => 'mendeley',
            'provider_id' => isset($raw['id']) ? (string) $raw['id'] : null,
        ];
    }

    private function requireConnected(User $user): void
    {
        if (! $this->isConfigured()) {
            throw new MendeleyUnavailableException(self::NOT_CONFIGURED_MESSAGE);
        }

        if (! $this->isConnected($user)) {
            throw new MendeleyUnavailableException(
                'Mendeley tidak terhubung. Hubungkan Mendeley di dashboard terlebih dahulu.'
            );
        }
    }

    /** Live check: profile (+ library count) → update the local row. */
    private function refreshFromLive(MendeleyConnection $connection): array
    {
        $profile = $this->client->profile();

        if ($profile->rateLimited) {
            $connection->update([
                'status' => 'unavailable',
                'last_error' => 'Batas laju Mendeley tercapai, coba lagi nanti.',
            ]);

            return $this->summaryFrom($connection->fresh(), checkedAt: now()->toDateTimeString());
        }

        if (! $profile->ok || ! is_array($profile->data)) {
            $connection->update([
                'status' => 'unavailable',
                'last_error' => $profile->error ?? 'Mendeley tidak dapat dihubungi.',
            ]);

            return $this->summaryFrom($connection->fresh(), checkedAt: now()->toDateTimeString());
        }

        $data = $profile->data;
        $name = (string) ($data['display_name'] ?? '');
        if ($name === '') {
            $name = trim(
                trim((string) ($data['first_name'] ?? '')).' '.trim((string) ($data['last_name'] ?? ''))
            );
        }

        $count = $connection->library_count;
        $listed = $this->client->listDocuments((int) config('mendeley.import_limit', 100));
        if ($listed->ok && is_array($listed->data)) {
            $count = count($listed->data);
        }

        $connection->update([
            'status' => 'connected',
            'profile_name' => $name !== '' ? $name : null,
            'profile_email' => isset($data['email']) && is_string($data['email']) ? $data['email'] : null,
            'mendeley_user_id' => isset($data['id']) ? (string) $data['id'] : null,
            'library_count' => $count,
            'connected_at' => $connection->connected_at ?? now(),
            'last_error' => null,
        ]);

        return $this->summaryFrom($connection->fresh(), checkedAt: now()->toDateTimeString());
    }

    /** @return array{status: string, profile_name: string|null, profile_email: string|null, library_count: int, last_error: string|null, connected_at: string|null, last_sync_at: string|null, checked_at: string|null} */
    private function summaryFrom(MendeleyConnection $connection, ?string $checkedAt): array
    {
        return [
            'status' => $connection->status,
            'profile_name' => $connection->profile_name,
            'profile_email' => $connection->profile_email,
            'library_count' => (int) $connection->library_count,
            'last_error' => $connection->last_error,
            'connected_at' => $connection->connected_at?->toDateTimeString(),
            'last_sync_at' => $connection->last_sync_at?->toDateTimeString(),
            'checked_at' => $checkedAt,
        ];
    }

    private function touchSync(User $user, ?int $libraryCount = null): void
    {
        $updates = ['last_sync_at' => now()];
        if ($libraryCount !== null) {
            $updates['library_count'] = $libraryCount;
        }

        MendeleyConnection::where('user_id', $user->id)->update($updates);
    }

    /**
     * Finish the latest 'running' log for this scope (created at dispatch
     * time), or create a final log when none exists (e.g. the service was
     * called directly, not through a job).
     */
    private function finishSyncLog(
        User $user,
        ?int $projectId,
        ?int $savedPaperId,
        string $direction,
        string $status,
        int $importedCount = 0,
        int $skippedCount = 0,
        int $failedCount = 0,
        ?string $message = null,
    ): MendeleySyncLog {
        $running = MendeleySyncLog::where('user_id', $user->id)
            ->where('direction', $direction)
            ->where('status', 'running')
            ->when($projectId !== null, fn ($q) => $q->where('project_id', $projectId))
            ->when($savedPaperId !== null, fn ($q) => $q->where('saved_paper_id', $savedPaperId))
            ->latest('id')
            ->first();

        $attributes = [
            'status' => $status,
            'imported_count' => $importedCount,
            'skipped_count' => $skippedCount,
            'failed_count' => $failedCount,
            'message' => $message !== null ? mb_substr($message, 0, 500) : null,
        ];

        if ($running !== null) {
            $running->update($attributes);

            return $running->fresh();
        }

        return MendeleySyncLog::create(array_merge([
            'user_id' => $user->id,
            'project_id' => $projectId,
            'saved_paper_id' => $savedPaperId,
            'direction' => $direction,
        ], $attributes));
    }
}
