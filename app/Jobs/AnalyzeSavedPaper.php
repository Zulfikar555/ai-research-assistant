<?php

namespace App\Jobs;

use App\Jobs\NotifyTelegramAnalysisJob;
use App\Models\PaperAnalysis;
use App\Models\PaperFullText;
use App\Services\AiAnalysis\Exceptions\LlmRateLimitedException;
use App\Services\AiAnalysis\Exceptions\LlmUnavailableException;
use App\Services\AiAnalysis\LiteratureAnalysisService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs one AI literature analysis off the request cycle (Redis queue).
 * The analysis row is the source of truth for the UI status
 * (queued/running/done/failed) — a transport failure never crashes the
 * job, it is recorded on the row with a clear message. A rate limit
 * releases the job back to the queue once; after the attempts are spent
 * the analysis fails with a rate-limit message.
 */
class AnalyzeSavedPaper implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    public function __construct(
        public readonly int $analysisId,
        public readonly bool $useFullText = false,
    ) {
        $this->onQueue('ai-analysis');
    }

    public function handle(LiteratureAnalysisService $service): void
    {
        $analysis = PaperAnalysis::find($this->analysisId);

        if ($analysis === null || $analysis->status === 'done') {
            return;
        }

        $analysis->update(['status' => 'running']);

        $fullText = null;
        if ($this->useFullText) {
            $fullText = PaperFullText::where('paper_id', $analysis->savedPaper->paper_id)
                ->where('status', 'ready')
                ->first();

            if ($fullText === null || ! $fullText->isReady()) {
                // The user asked for a full-text analysis, but the text is
                // gone — fail honestly instead of silently falling back to
                // abstract scope and mislabelling the result.
                $analysis->update([
                    'status' => 'failed',
                    'error_message' => 'Full text tidak lagi tersedia. Ambil ulang dari sumber open access.',
                ]);

                $this->notifyTelegramIfTerminal($analysis);

                return;
            }
        }

        try {
            $service->analyze($analysis, $fullText);
        } catch (LlmRateLimitedException $exception) {
            if ($this->attempts() < $this->tries) {
                $analysis->update(['status' => 'queued']);
                $this->release(max(1, min($exception->retryAfter, 300)));

                Log::warning('ai.analysis.rate_limited', [
                    'analysis_id' => $this->analysisId,
                    'retry_after' => $exception->retryAfter,
                ]);

                return;
            }

            $analysis->update([
                'status' => 'failed',
                'error_message' => 'Batas laju LLM tercapai, coba lagi nanti.',
            ]);
        } catch (LlmUnavailableException $exception) {
            $analysis->update([
                'status' => 'failed',
                'error_message' => $exception->userMessage(),
            ]);

            Log::warning('ai.analysis.unavailable', [
                'analysis_id' => $this->analysisId,
                'message' => $exception->getMessage(),
            ]);
        }

        $this->notifyTelegramIfTerminal($analysis);
    }

    /**
     * When the analysis was requested from Telegram (notify_chat_id set)
     * and reached a terminal state (done/failed), queue the Telegram
     * notification. Web-requested analyses (notify_chat_id null) and
     * still-queued runs (rate-limit release) never notify.
     */
    private function notifyTelegramIfTerminal(PaperAnalysis $analysis): void
    {
        $analysis->refresh();

        if ($analysis->notify_chat_id === null) {
            return;
        }

        if (! in_array($analysis->status, ['done', 'failed'], true)) {
            return;
        }

        NotifyTelegramAnalysisJob::dispatch($analysis->id);
    }

    public function failed(Throwable $exception): void
    {
        PaperAnalysis::find($this->analysisId)?->update([
            'status' => 'failed',
            'error_message' => 'Analisis gagal: '.mb_substr($exception->getMessage(), 0, 500),
        ]);

        $analysis = PaperAnalysis::find($this->analysisId);

        if ($analysis !== null && $analysis->notify_chat_id !== null) {
            NotifyTelegramAnalysisJob::dispatch($analysis->id);
        }

        Log::error('ai.analysis.failed', [
            'analysis_id' => $this->analysisId,
            'message' => $exception->getMessage(),
        ]);
    }
}
