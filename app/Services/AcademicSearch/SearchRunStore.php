<?php

namespace App\Services\AcademicSearch;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;

/**
 * Search runs live in the cache for a short while (nothing is written to the
 * database in Phase 3). This class is the single place that knows the key
 * format, so the controller and the queued job cannot drift apart.
 */
class SearchRunStore
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public function __construct(
        private readonly ?CacheRepository $store = null,
        private readonly ?int $ttl = null,
    ) {}

    public static function make(): self
    {
        return new self(
            Cache::store(config('academic.cache_store')),
            (int) config('academic.result_ttl', 3600)
        );
    }

    public function key(int $projectId, string $searchId): string
    {
        return 'academic-search:'.$projectId.':'.$searchId;
    }

    /** @return array<string, mixed>|null */
    public function get(int $projectId, string $searchId): ?array
    {
        $value = $this->cache()->get($this->key($projectId, $searchId));

        return is_array($value) ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $criteria
     * @return array<string, mixed>
     */
    public function start(int $projectId, string $searchId, array $criteria): array
    {
        $run = [
            'status' => self::STATUS_QUEUED,
            'criteria' => $criteria,
            'results' => [],
            'errors' => [],
            'providers' => [],
            'total' => 0,
            'created_at' => now()->toIso8601String(),
            'finished_at' => null,
        ];

        $this->cache()->put($this->key($projectId, $searchId), $run, $this->cacheTtl());

        return $run;
    }

    public function markRunning(int $projectId, string $searchId): void
    {
        $run = $this->get($projectId, $searchId) ?? [];
        $run['status'] = self::STATUS_RUNNING;
        $run['started_at'] = now()->toIso8601String();
        $this->cache()->put($this->key($projectId, $searchId), $run, $this->cacheTtl());
    }

    /** @param array<string, mixed> $result */
    public function complete(int $projectId, string $searchId, array $result): void
    {
        $run = $this->get($projectId, $searchId) ?? [];
        $run = array_merge($run, $result, [
            'status' => self::STATUS_COMPLETED,
            'finished_at' => now()->toIso8601String(),
        ]);

        $this->cache()->put($this->key($projectId, $searchId), $run, $this->cacheTtl());
    }

    public function fail(int $projectId, string $searchId, string $message): void
    {
        $run = $this->get($projectId, $searchId) ?? [];
        $run['status'] = self::STATUS_FAILED;
        $run['errors'] = array_merge((array) ($run['errors'] ?? []), ['search' => $message]);
        $run['finished_at'] = now()->toIso8601String();

        $this->cache()->put($this->key($projectId, $searchId), $run, $this->cacheTtl());
    }

    private function cache(): CacheRepository
    {
        return $this->store ?? Cache::store(config('academic.cache_store'));
    }

    private function cacheTtl(): int
    {
        return $this->ttl ?? (int) config('academic.result_ttl', 3600);
    }
}
