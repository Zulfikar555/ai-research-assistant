<?php

namespace App\Jobs;

use App\Models\PaperFullText;
use App\Services\AcademicSearch\Exceptions\ProviderRateLimitedException;
use App\Services\AiAnalysis\FullTextService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fetches + extracts the legal open-access full text of one saved paper
 * off the request cycle (Redis queue). The PaperFullText row is the
 * source of truth for the UI status (pending/running/ready/failed/
 * unavailable). A rate limit from the OA lookup releases the job back
 * to the queue once; every other failure is recorded honestly on the
 * row by FullTextService, never as a crash.
 */
class FetchFullText implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    public function __construct(
        public readonly int $fullTextId,
    ) {
        $this->onQueue('ai-analysis');
    }

    public function handle(FullTextService $service): void
    {
        $record = PaperFullText::find($this->fullTextId);

        if ($record === null || $record->status === 'ready') {
            return;
        }

        try {
            $service->fetch($record);
        } catch (ProviderRateLimitedException $exception) {
            if ($this->attempts() < $this->tries) {
                $record->update(['status' => 'pending']);
                $this->release(max(1, min($exception->retryAfter, 300)));

                Log::warning('ai.fulltext.rate_limited', [
                    'full_text_id' => $this->fullTextId,
                    'retry_after' => $exception->retryAfter,
                ]);

                return;
            }

            $record->update([
                'status' => 'failed',
                'error_message' => 'Batas laju API tercapai, coba lagi nanti.',
            ]);
        }
    }

    public function failed(Throwable $exception): void
    {
        PaperFullText::find($this->fullTextId)?->update([
            'status' => 'failed',
            'error_message' => 'Pengambilan full text gagal: '.mb_substr($exception->getMessage(), 0, 500),
        ]);

        Log::error('ai.fulltext.failed', [
            'full_text_id' => $this->fullTextId,
            'message' => $exception->getMessage(),
        ]);
    }
}
