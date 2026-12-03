<?php

namespace App\Jobs;

use App\Models\ResearchProject;
use App\Services\Mendeley\MendeleyRateLimitedException;
use App\Services\Mendeley\MendeleyService;
use App\Services\Mendeley\MendeleyUnavailableException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Imports the user's Mendeley library documents into one project's
 * workspace off the request cycle (Redis queue). The latest
 * mendeley_sync_logs row for the project is the UI's source of truth
 * (done/partial/failed + counts). A rate limit releases the job back
 * to the queue once; every other failure is recorded honestly by
 * MendeleyService, never as a crash.
 */
class ImportFromMendeley implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    public function __construct(
        public readonly int $projectId,
    ) {
        $this->onQueue(config('mendeley.queue', 'mendeley'));
    }

    public function handle(MendeleyService $service): void
    {
        $project = ResearchProject::find($this->projectId);

        if ($project === null) {
            return;
        }

        try {
            $service->importDocuments($project, (int) config('mendeley.import_limit', 100));
        } catch (MendeleyRateLimitedException $exception) {
            if ($this->attempts() < $this->tries) {
                $this->release($exception->retryAfter);

                Log::warning('mendeley.import.rate_limited', [
                    'project_id' => $this->projectId,
                    'retry_after' => $exception->retryAfter,
                ]);

                return;
            }

            Log::warning('mendeley.import.rate_limited_final', [
                'project_id' => $this->projectId,
            ]);
        } catch (MendeleyUnavailableException $exception) {
            Log::warning('mendeley.import.unavailable', [
                'project_id' => $this->projectId,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('mendeley.import.failed', [
            'project_id' => $this->projectId,
            'message' => $exception->getMessage(),
        ]);
    }
}
