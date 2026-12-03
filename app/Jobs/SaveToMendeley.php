<?php

namespace App\Jobs;

use App\Models\SavedPaper;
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
 * Saves one saved paper to the user's Mendeley library off the request
 * cycle (Redis queue). The saved_papers.mendeley_document_id column is
 * the source of truth for the UI: filled = saved. A rate limit releases
 * the job back to the queue once; every other failure is recorded
 * honestly in mendeley_sync_logs by MendeleyService, never as a crash.
 */
class SaveToMendeley implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(
        public readonly int $savedPaperId,
    ) {
        $this->onQueue(config('mendeley.queue', 'mendeley'));
    }

    public function handle(MendeleyService $service): void
    {
        $saved = SavedPaper::find($this->savedPaperId);

        if ($saved === null) {
            return;
        }

        // Duplicate dispatch racing the first one: the paper is already
        // saved, so just close the pending log as done — and still
        // chain the PDF upload (the first run may have been dispatched
        // before the upload feature existed, or failed to dispatch).
        if ($saved->mendeley_document_id !== null) {
            $service->markExportDone($saved);

            UploadPdfToMendeley::dispatch($saved->id);

            return;
        }

        try {
            $service->savePaper($saved);
        } catch (MendeleyRateLimitedException $exception) {
            if ($this->attempts() < $this->tries) {
                $this->release($exception->retryAfter);

                Log::warning('mendeley.save.rate_limited', [
                    'saved_paper_id' => $this->savedPaperId,
                    'retry_after' => $exception->retryAfter,
                ]);

                return;
            }

            Log::warning('mendeley.save.rate_limited_final', [
                'saved_paper_id' => $this->savedPaperId,
            ]);
        } catch (MendeleyUnavailableException $exception) {
            Log::warning('mendeley.save.unavailable', [
                'saved_paper_id' => $this->savedPaperId,
                'message' => $exception->getMessage(),
            ]);
        }

        // The metadata is saved: hand the row to the PDF upload job.
        // A missing/failed PDF must never fail the metadata save, so
        // the upload runs as its own job — if the metadata failed
        // (no document id), nothing is dispatched.
        if ($saved->fresh()->mendeley_document_id !== null) {
            UploadPdfToMendeley::dispatch($saved->id);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('mendeley.save.failed', [
            'saved_paper_id' => $this->savedPaperId,
            'message' => $exception->getMessage(),
        ]);
    }
}
