<?php

namespace App\Jobs;

use App\Models\KeywordSet;
use App\Services\AiAnalysis\Exceptions\LlmRateLimitedException;
use App\Services\AiAnalysis\Exceptions\LlmUnavailableException;
use App\Services\AiAnalysis\KeywordResearchService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs one keyword generation off the request cycle (Redis queue).
 * Mirrors AnalyzeSavedPaper: the keyword-set row is the source of truth
 * for the UI status (queued/running/done/failed); a rate limit releases
 * the job back to the queue once, a transport failure is recorded.
 */
class GenerateKeywords implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    public function __construct(
        public readonly int $keywordSetId,
    ) {
        $this->onQueue('ai-analysis');
    }

    public function handle(KeywordResearchService $service): void
    {
        $set = KeywordSet::find($this->keywordSetId);

        if ($set === null || $set->status === 'done') {
            return;
        }

        $set->update(['status' => 'running']);

        try {
            $service->generate($set);
        } catch (LlmRateLimitedException $exception) {
            if ($this->attempts() < $this->tries) {
                $set->update(['status' => 'queued']);
                $this->release(max(1, min($exception->retryAfter, 300)));

                Log::warning('ai.keywords.rate_limited', [
                    'keyword_set_id' => $this->keywordSetId,
                    'retry_after' => $exception->retryAfter,
                ]);

                return;
            }

            $set->update([
                'status' => 'failed',
                'error_message' => 'Batas laju LLM tercapai, coba lagi nanti.',
            ]);
        } catch (LlmUnavailableException $exception) {
            $set->update([
                'status' => 'failed',
                'error_message' => $exception->userMessage(),
            ]);

            Log::warning('ai.keywords.unavailable', [
                'keyword_set_id' => $this->keywordSetId,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    public function failed(Throwable $exception): void
    {
        KeywordSet::find($this->keywordSetId)?->update([
            'status' => 'failed',
            'error_message' => 'Generate kata kunci gagal: '.mb_substr($exception->getMessage(), 0, 500),
        ]);

        Log::error('ai.keywords.failed', [
            'keyword_set_id' => $this->keywordSetId,
            'message' => $exception->getMessage(),
        ]);
    }
}
