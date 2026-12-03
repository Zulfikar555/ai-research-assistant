<?php

namespace App\Jobs;

use App\Models\BotChat;
use App\Models\ResearchProject;
use App\Services\AcademicSearch\AcademicSearchService;
use App\Services\Telegram\TelegramService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs a Telegram /search off the poll cycle (queue `telegram`) and
 * replies with a SHORT summary: top 5 results plus a link to the web
 * search page (prefilled query) for the full list and saving. Long
 * results are never dumped into the chat.
 */
class TelegramSearchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 180;

    public function __construct(
        public readonly int $userId,
        public readonly int $projectId,
        public readonly string $chatId,
        public readonly string $query,
    ) {
        $this->onQueue('telegram');
    }

    public function handle(AcademicSearchService $search, TelegramService $telegram): void
    {
        if (BotChat::where('chat_id', $this->chatId)->where('user_id', $this->userId)->doesntExist()) {
            Log::info('telegram.search_skipped', ['chat_id' => $this->chatId, 'reason' => 'chat_unbound']);

            return;
        }

        $project = ResearchProject::find($this->projectId);

        if ($project === null) {
            $telegram->sendToChat($this->chatId, 'Proyek tidak ditemukan lagi.', null, 'search');

            return;
        }

        $result = $search->search(['query' => $this->query]);

        $lines = ["Hasil pencarian \"{$this->query}\" ({$result['total']} hasil):", ''];

        foreach (array_slice($result['results'], 0, 5) as $index => $paper) {
            $title = $this->short((string) ($paper['title'] ?? 'Tanpa judul'), 120);
            $year = $paper['year'] ?? '?';
            $authors = implode(', ', array_slice((array) ($paper['authors'] ?? []), 0, 2));
            $source = (string) ($paper['source'] ?? $paper['publisher'] ?? '');
            $lines[] = ($index + 1).". {$title} ({$year})";
            if ($authors !== '') {
                $lines[] = '   '.$this->short($authors, 100);
            }
            if ($source !== '') {
                $lines[] = '   '.$this->short($source, 100);
            }
            if (! empty($paper['doi'])) {
                $lines[] = '   DOI: '.(string) $paper['doi'];
            }
            $lines[] = '';
        }

        if ($result['total'] === 0) {
            $lines[] = 'Tidak ada hasil yang cocok. Coba kata kunci lain.';
            $lines[] = '';
        }

        if ($result['errors'] !== []) {
            $failed = implode(', ', array_keys($result['errors']));
            $lines[] = "Sebagian sumber gagal ({$failed}) — hasil di atas hanya dari sumber yang berhasil.";
            $lines[] = '';
        }

        $lines[] = 'Lihat semua + simpan di web: '.$telegram->workspaceUrl(
            "/projects/{$project->id}/search?q=".urlencode($this->query)
        );

        $telegram->sendToChat($this->chatId, implode("\n", $lines), $project->user, 'search');
    }

    public function failed(Throwable $exception): void
    {
        Log::error('telegram.search_failed', [
            'project_id' => $this->projectId,
            'query' => $this->query,
            'message' => $exception->getMessage(),
        ]);

        try {
            app(TelegramService::class)->sendToChat(
                $this->chatId,
                "Pencarian \"{$this->query}\" gagal: ".$this->short($exception->getMessage(), 200),
                null,
                'search'
            );
        } catch (Throwable) {
            // Best effort only — the failure is already logged above.
        }
    }

    private function short(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return mb_substr($text, 0, max(0, $max - 3)).'...';
    }
}
