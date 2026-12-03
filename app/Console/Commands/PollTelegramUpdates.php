<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramService;
use Illuminate\Console\Command;

/**
 * Long polling for the Telegram bot. This VM has no public ports, so a
 * webhook cannot reach it — polling is the working path. Register it in
 * the scheduler (every minute) or run it in the foreground with --loop.
 * Each pass is idempotent: the offset only advances past updates that
 * have been handled (or logged as poison and skipped).
 */
class PollTelegramUpdates extends Command
{
    protected $signature = 'telegram:poll {--loop : Keep polling until interrupted} {--timeout=0 : Long-poll seconds per getUpdates call}';

    protected $description = 'Poll Telegram getUpdates and handle bot commands (long polling).';

    public function handle(TelegramService $telegram): int
    {
        // In webhook mode Telegram pushes updates and getUpdates
        // returns 409 — polling must not run alongside a webhook.
        if ((string) config('telegram.mode', 'poll') === 'webhook') {
            $this->error('Mode webhook aktif — polling dimatikan (webhook Telegram sudah terdaftar, getUpdates akan 409).');

            return self::FAILURE;
        }

        $loop = (bool) $this->option('loop');
        $timeout = max(0, (int) $this->option('timeout'));

        do {
            $stats = $telegram->pollOnce($timeout);

            if ($stats['ok']) {
                $this->info("Telegram poll: {$stats['handled']}/{$stats['count']} updates handled.");
            } else {
                $this->error('Telegram poll gagal: '.($stats['error'] ?? 'tidak diketahui'));
            }

            if ($loop) {
                sleep(max(1, (int) config('telegram.poll_sleep_seconds', 5)));
            }
        } while ($loop);

        return $stats['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
