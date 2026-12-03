<?php

namespace App\Jobs;

use App\Models\SavedPaper;
use App\Services\AcademicSearch\Exceptions\ProviderRateLimitedException;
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
 * Attach the legal OA PDF of an already-saved paper to its Mendeley
 * entry, off the request cycle (Redis queue, `mendeley` queue — the
 * same queue as SaveToMendeley). Dispatched by SaveToMendeley after
 * the metadata save succeeds, so a missing/failed PDF can never
 * break metadata sync.
 *
 * Retry policy: Mendeley/Unpaywall 429 releases with the server's
 * retry delay; transient failures release 60 s then 300 s; the
 * final attempt always leaves a terminal pdf_status
 * (uploaded | unavailable | failed) — a row is never stuck on
 * 'pending'. Permanent failures are already converted to 'failed'
 * by the service and never reach the catch blocks.
 */
class UploadPdfToMendeley implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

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

        if ($saved->mendeley_document_id === null) {
            return;
        }

        if ($saved->pdf_status === 'uploaded' || $saved->mendeley_file_id !== null) {
            return;
        }

        if (! (bool) config('mendeley.pdf_upload.enabled', true)) {
            return;
        }

        try {
            $service->uploadPdf($saved);
        } catch (MendeleyRateLimitedException $exception) {
            if ($this->attempts() < $this->tries) {
                $this->release($exception->retryAfter);

                Log::warning('mendeley.pdf_upload.rate_limited', [
                    'saved_paper_id' => $this->savedPaperId,
                    'retry_after' => $exception->retryAfter,
                ]);

                return;
            }

            $service->markPdfFailed($saved, 'Batas laju Mendeley tercapai, coba lagi nanti.');
        } catch (ProviderRateLimitedException) {
            if ($this->attempts() < $this->tries) {
                $this->release(60);

                Log::warning('mendeley.pdf_upload.unpaywall_rate_limited', [
                    'saved_paper_id' => $this->savedPaperId,
                ]);

                return;
            }

            $service->markPdfFailed($saved, 'Unpaywall membatasi laju, coba lagi nanti.');
        } catch (MendeleyUnavailableException $exception) {
            if ($this->attempts() < $this->tries) {
                $backoff = (array) config('mendeley.pdf_upload.retry_backoff_seconds', [60, 300]);
                $delay = (int) ($backoff[$this->attempts() - 1] ?? end($backoff));
                $this->release($delay);

                Log::warning('mendeley.pdf_upload.unavailable', [
                    'saved_paper_id' => $this->savedPaperId,
                    'attempt' => $this->attempts(),
                    'message' => $exception->getMessage(),
                ]);

                return;
            }

            $service->markPdfFailed($saved, $exception->getMessage());
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('mendeley.pdf_upload.failed', [
            'saved_paper_id' => $this->savedPaperId,
            'message' => $exception->getMessage(),
        ]);
    }
}
