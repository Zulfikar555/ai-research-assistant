<?php

namespace App\Jobs;

use App\Services\AcademicSearch\AcademicSearchService;
use App\Services\AcademicSearch\SearchRunStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs a journal search off the request cycle (Redis queue). The run is written
 * to the cache store only — Phase 3 explicitly does not persist papers.
 */
class SearchAcademicPapers implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    /**
     * @param  array<string, mixed>  $criteria
     */
    public function __construct(
        public readonly int $projectId,
        public readonly string $searchId,
        public readonly array $criteria,
    ) {
        $this->onQueue('academic-search');
    }

    public function handle(AcademicSearchService $search, SearchRunStore $runs): void
    {
        $runs->markRunning($this->projectId, $this->searchId);

        $result = $search->search($this->criteria);

        $runs->complete($this->projectId, $this->searchId, [
            'results' => $result['results'],
            'errors' => $result['errors'],
            'providers' => $result['providers'],
            'total' => $result['total'],
        ]);

        Log::info('academic.search.completed', [
            'project_id' => $this->projectId,
            'search_id' => $this->searchId,
            'total' => $result['total'],
            'errors' => array_keys($result['errors']),
        ]);
    }

    public function failed(Throwable $exception): void
    {
        SearchRunStore::make()->fail($this->projectId, $this->searchId, $exception->getMessage());

        Log::error('academic.search.failed', [
            'project_id' => $this->projectId,
            'search_id' => $this->searchId,
            'message' => $exception->getMessage(),
        ]);
    }
}
