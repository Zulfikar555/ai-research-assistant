<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Telegram Bot API client that runs the verified helper (see
 * custom.telegram-bot/CONNECTOR.md) via Symfony Process and parses its
 * JSON. The helper mints an hsurr: surrogate per call and inserts it RAW
 * into the URL path; the runtime swaps in the real bot token on egress
 * to api.telegram.org. No credential is read from any file here, and no
 * token ever appears in a log.
 */
class ProcessTelegramClient implements TelegramClientInterface
{
    public function __construct(
        private readonly string $helperPath,
        private readonly int $timeout = 30,
    ) {}

    public function getMe(): TelegramResult
    {
        $result = $this->run(['getMe']);

        if (! $result->ok) {
            return $result;
        }

        return TelegramResult::success($result->status, $result->data['result'] ?? null);
    }

    public function getUpdates(?int $offset = null, int $timeout = 0): TelegramResult
    {
        $args = ['getUpdates'];

        if ($offset !== null) {
            $args[] = '--offset';
            $args[] = (string) $offset;
        }

        if ($timeout > 0) {
            $args[] = '--timeout';
            $args[] = (string) $timeout;
        }

        $result = $this->run($args, max($this->timeout, $timeout + 10));

        if (! $result->ok) {
            return $result;
        }

        return TelegramResult::success($result->status, $result->data['updates'] ?? []);
    }

    public function sendMessage(string $chatId, string $text): TelegramResult
    {
        $result = $this->run(['sendMessage', '--chat-id', $chatId, '--text', $text]);

        if (! $result->ok) {
            return $result;
        }

        return TelegramResult::success($result->status, $result->data['message'] ?? null);
    }

    public function deleteMessage(string $chatId, int $messageId): TelegramResult
    {
        return $this->run(['deleteMessage', '--chat-id', $chatId, '--message-id', (string) $messageId]);
    }

    public function setWebhook(string $url, ?string $secretToken = null, bool $dropPendingUpdates = false): TelegramResult
    {
        $args = ['setWebhook', '--url', $url];

        if ($secretToken !== null && $secretToken !== '') {
            $args[] = '--secret-token';
            $args[] = $secretToken;
        }

        if ($dropPendingUpdates) {
            $args[] = '--drop-pending-updates';
        }

        return $this->run($args);
    }

    public function deleteWebhook(bool $dropPendingUpdates = false): TelegramResult
    {
        $args = ['deleteWebhook'];

        if ($dropPendingUpdates) {
            $args[] = '--drop-pending-updates';
        }

        return $this->run($args);
    }

    public function getWebhookInfo(): TelegramResult
    {
        $result = $this->run(['getWebhookInfo']);

        if (! $result->ok) {
            return $result;
        }

        return TelegramResult::success($result->status, $result->data['result'] ?? null);
    }

    /** @param  list<string>  $args */
    private function run(array $args, ?int $timeout = null): TelegramResult
    {
        if ($this->helperPath === '' || ! is_file($this->helperPath)) {
            Log::warning('telegram.helper_missing', ['helper' => $this->helperPath]);

            return TelegramResult::failure(null, 'Helper Telegram tidak ditemukan di server.');
        }

        $process = new Process(
            array_merge(['python3', $this->helperPath], $args),
            timeout: $timeout ?? $this->timeout
        );

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            Log::warning('telegram.helper_timeout', ['args' => $args[0] ?? null]);

            return TelegramResult::failure(null, 'Telegram tidak menjawab tepat waktu, coba lagi nanti.');
        }

        $stdout = trim($process->getOutput());

        if ($stdout === '') {
            Log::warning('telegram.helper_empty_output', [
                'command' => $args[0] ?? null,
                'exit_code' => $process->getExitCode(),
                'stderr' => mb_substr($process->getErrorOutput(), 0, 300),
            ]);

            return TelegramResult::failure(null, 'Telegram tidak memberikan jawaban yang bisa dibaca.');
        }

        $decoded = json_decode($stdout, true);

        if (! is_array($decoded) || ! array_key_exists('status', $decoded)) {
            Log::warning('telegram.helper_bad_json', ['command' => $args[0] ?? null]);

            return TelegramResult::failure(null, 'Telegram tidak memberikan jawaban yang bisa dibaca.');
        }

        $status = $decoded['status'] !== null ? (int) $decoded['status'] : null;

        if ($status !== null && $status >= 200 && $status < 300) {
            return TelegramResult::success($status, $decoded);
        }

        $detail = $decoded['error'] ?? null;
        $message = is_string($detail) ? $detail : null;
        $retryAfter = isset($decoded['retry_after']) ? (int) $decoded['retry_after'] : null;

        return match (true) {
            $status === 401 => TelegramResult::failure($status, 'Token bot Telegram ditolak. Periksa kredensial bot di vault.', unauthorized: true),
            $status === 403 => TelegramResult::failure($status, 'Telegram menolak permintaan ini (bot diblokir atau tidak berizin).'),
            $status === 404 => TelegramResult::failure($status, 'Telegram tidak mengenali permintaan ini.'),
            $status === 429 => TelegramResult::failure(
                $status,
                'Batas laju Telegram tercapai, coba lagi nanti.',
                rateLimited: true,
                retryAfter: $retryAfter,
            ),
            default => TelegramResult::failure(
                $status,
                $message !== null && $message !== '' ? mb_substr($message, 0, 300) : "Telegram mengembalikan status {$status}.",
            ),
        };
    }
}
