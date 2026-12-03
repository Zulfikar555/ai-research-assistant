<?php

namespace App\Jobs;

use App\Models\ResearchComparison;
use App\Services\AiAnalysis\Exceptions\LlmRateLimitedException;
use App\Services\AiAnalysis\Exceptions\LlmUnavailableException;
use App\Services\AiAnalysis\ResearchComparisonService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Builds one literature comparison off the request cycle (Redis queue).
 * Same failure contract as AnalyzeSavedPaper: transport failures are
 * recorded on the row, a rate limit releases the job once.
 */
class BuildResearchComparison implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    public function __construct(
        public readonly int $comparisonId,
    ) {
        $this->onQueue('ai-analysis');
    }

    public function handle(ResearchComparisonService $service): void
    {
        $comparison = ResearchComparison::find($this->comparisonId);

        if ($comparison === null || $comparison->status === 'done') {
            return;
        }

        $comparison->update(['status' => 'running']);

        try {
            $service->build($comparison);
        } catch (LlmRateLimitedException $exception) {
            if ($this->attempts() < $this->tries) {
                $comparison->update(['status' => 'queued']);
                $this->release(max(1, min($exception->retryAfter, 300)));

                Log::warning('ai.comparison.rate_limited', [
                    'comparison_id' => $this->comparisonId,
                    'retry_after' => $exception->retryAfter,
                ]);

                return;
            }

            $comparison->update([
                'status' => 'failed',
                'error_message' => 'Batas laju LLM tercapai, coba lagi nanti.',
            ]);
        } catch (LlmUnavailableException $exception) {
            $comparison->update([
                'status' => 'failed',
                'error_message' => $exception->userMessage(),
            ]);

            Log::warning('ai.comparison.unavailable', [
                'comparison_id' => $this->comparisonId,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    public function failed(Throwable $exception): void
    {
        ResearchComparison::find($this->comparisonId)?->update([
            'status' => 'failed',
            'error_message' => 'Perbandingan gagal: '.mb_substr($exception->getMessage(), 0, 500),
        ]);

        Log::error('ai.comparison.failed', [
            'comparison_id' => $this->comparisonId,
            'message' => $exception->getMessage(),
        ]);
    }
}
