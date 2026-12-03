<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramClientInterface;
use Illuminate\Console\Command;

/**
 * Register (or remove) the Telegram webhook for a public deployment
 * (EthioDeploy). The webhook URL is APP_URL + /telegram/webhook and the
 * app-generated TELEGRAM_WEBHOOK_SECRET is sent with it. Locally the
 * webhook cannot work (no public ports) — use telegram:poll instead.
 * Refuses a localhost APP_URL unless --force is passed.
 */
class RegisterTelegramWebhook extends Command
{
    protected $signature = 'telegram:webhook {--delete : Remove the webhook instead of registering it} {--drop-pending-updates : Drop pending updates when registering} {--force : Allow a localhost APP_URL}';

    protected $description = 'Register (or remove) the Telegram webhook for a public deployment.';

    public function handle(TelegramClientInterface $client): int
    {
        if ($this->option('delete')) {
            $result = $client->deleteWebhook((bool) $this->option('drop-pending-updates'));

            if (! $result->ok) {
                $this->error('Gagal menghapus webhook: '.($result->error ?? 'tidak diketahui'));

                return self::FAILURE;
            }

            $this->info('Webhook Telegram dihapus. Polling bisa dipakai lagi (TELEGRAM_MODE=poll).');

            return self::SUCCESS;
        }

        $url = rtrim((string) config('app.url'), '/').'/telegram/webhook';
        $host = (string) parse_url($url, PHP_URL_HOST);

        if (($host === 'localhost' || $host === '127.0.0.1') && ! $this->option('force')) {
            $this->error('APP_URL masih localhost — webhook Telegram butuh URL publik. Pakai --force untuk tetap lanjut.');

            return self::FAILURE;
        }

        $secret = (string) config('telegram.webhook_secret', '');
        $result = $client->setWebhook(
            $url,
            $secret !== '' ? $secret : null,
            (bool) $this->option('drop-pending-updates')
        );

        if (! $result->ok) {
            $this->error('Gagal mendaftarkan webhook: '.($result->error ?? 'tidak diketahui'));

            return self::FAILURE;
        }

        $this->info("Webhook terdaftar: {$url}");

        $info = $client->getWebhookInfo();

        if ($info->ok && is_array($info->data)) {
            $this->line('URL terdaftar: '.($info->data['url'] ?? '-'));
            $this->line('Pending updates: '.($info->data['pending_update_count'] ?? '?'));
        }

        return self::SUCCESS;
    }
}
