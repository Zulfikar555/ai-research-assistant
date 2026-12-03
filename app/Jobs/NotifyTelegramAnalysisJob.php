<?php

namespace App\Jobs;

use App\Models\PaperAnalysis;
use App\Services\Telegram\TelegramService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Sends the Telegram notification for an analysis that reached a
 * terminal state (done/failed). Only analyses requested from Telegram
 * (notify_chat_id set) produce a message; web-requested analyses never
 * notify. The service re-checks that the chat is still bound before
 * sending.
 */
class NotifyTelegramAnalysisJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 60;

    public function __construct(
        public readonly int $analysisId,
    ) {
        $this->onQueue('telegram');
    }

    public function handle(TelegramService $telegram): void
    {
        $analysis = PaperAnalysis::with('savedPaper.paper')->find($this->analysisId);

        if ($analysis === null) {
            return;
        }

        if (! in_array($analysis->status, ['done', 'failed'], true)) {
            return;
        }

        $telegram->notifyAnalysisDone($analysis);
    }
}
