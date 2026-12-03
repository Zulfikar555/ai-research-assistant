<?php

namespace App\Services\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Telegram Bot API client that calls api.telegram.org directly with the
 * bot token from TELEGRAM_BOT_TOKEN (env-direct mode for a public
 * deployment, e.g. EthioDeploy). Used only when the token is configured;
 * locally the vault helper (ProcessTelegramClient) is used instead.
 *
 * The token goes in the URL path (bot<token>/method) — that is the only
 * place the Bot API reads it. It is NEVER written to a log: error logs
 * carry only the HTTP status and Telegram's description, never the URL.
 *
 * Failure mapping mirrors ProcessTelegramClient so callers see the same
 * TelegramResult shape whichever client is bound.
 */
class HttpTelegramClient implements TelegramClientInterface
{
    public function __construct(
        private readonly string $botToken,
        private readonly int $timeout = 30,
    ) {}

    public function getMe(): TelegramResult
    {
        $result = $this->call('getMe');

        if (! $result->ok) {
            return $result;
        }

        return TelegramResult::success($result->status, $result->data);
    }

    public function getUpdates(?int $offset = null, int $timeout = 0): TelegramResult
    {
        $query = [];

        if ($offset !== null) {
            $query['offset'] = $offset;
        }

        if ($timeout > 0) {
            $query['timeout'] = $timeout;
        }

        $result = $this->call('getUpdates', $query, max($this->timeout, $timeout + 10));

        if (! $result->ok) {
            return $result;
        }

        return TelegramResult::success($result->status, is_array($result->data) ? $result->data : []);
    }

    public function sendMessage(string $chatId, string $text): TelegramResult
    {
        $result = $this->call('sendMessage', ['chat_id' => $chatId, 'text' => $text]);

        if (! $result->ok) {
            return $result;
        }

        return TelegramResult::success($result->status, $result->data);
    }

    public function deleteMessage(string $chatId, int $messageId): TelegramResult
    {
        return $this->call('deleteMessage', ['chat_id' => $chatId, 'message_id' => $messageId]);
    }

    public function setWebhook(string $url, ?string $secretToken = null, bool $dropPendingUpdates = false): TelegramResult
    {
        $payload = ['url' => $url];

        if ($secretToken !== null && $secretToken !== '') {
            $payload['secret_token'] = $secretToken;
        }

        if ($dropPendingUpdates) {
            $payload['drop_pending_updates'] = true;
        }

        return $this->call('setWebhook', $payload);
    }

    public function deleteWebhook(bool $dropPendingUpdates = false): TelegramResult
    {
        $payload = [];

        if ($dropPendingUpdates) {
            $payload['drop_pending_updates'] = true;
        }

        return $this->call('deleteWebhook', $payload);
    }

    public function getWebhookInfo(): TelegramResult
    {
        $result = $this->call('getWebhookInfo');

        if (! $result->ok) {
            return $result;
        }

        return TelegramResult::success($result->status, $result->data);
    }

    /**
     * One Bot API call. GET when the payload is empty and no body is
     * needed (getMe, getUpdates, getWebhookInfo); POST with a JSON body
     * otherwise. Returns the unwrapped `result` on success.
     *
     * @param  array<string, mixed>  $payload
     */
    private function call(string $method, array $payload = [], ?int $timeout = null): TelegramResult
    {
        $url = "https://api.telegram.org/bot{$this->botToken}/{$method}";

        try {
            $pending = Http::acceptJson()
                ->timeout($timeout ?? $this->timeout)
                ->connectTimeout(min(10, $timeout ?? $this->timeout));

            $response = $method === 'getMe' || $method === 'getWebhookInfo'
                || ($method === 'getUpdates' && $payload === [])
                ? $pending->get($url, $payload)
                : $pending->post($url, $payload);
        } catch (ConnectionException $exception) {
            Log::warning('telegram.http_connection_failed', [
                'method' => $method, 'message' => $exception->getMessage(),
            ]);

            return TelegramResult::failure(null, 'Telegram tidak dapat dihubungi.');
        }

        $status = $response->status();
        $body = $response->json();

        if (! is_array($body)) {
            Log::warning('telegram.http_bad_body', ['method' => $method, 'status' => $status]);

            return TelegramResult::failure($status, 'Telegram tidak memberikan jawaban yang bisa dibaca.');
        }

        if (($body['ok'] ?? false) === true) {
            return TelegramResult::success($status, $body['result'] ?? null);
        }

        $description = isset($body['description']) && is_string($body['description'])
            ? mb_substr($body['description'], 0, 300)
            : null;
        $retryAfter = isset($body['parameters']['retry_after'])
            ? (int) $body['parameters']['retry_after']
            : null;

        return match (true) {
            $status === 401 => TelegramResult::failure($status, 'Token bot Telegram ditolak. Periksa TELEGRAM_BOT_TOKEN di environment.', unauthorized: true),
            $status === 403 => TelegramResult::failure($status, 'Telegram menolak permintaan ini (bot diblokir atau tidak berizin).'),
            $status === 404 => TelegramResult::failure($status, 'Telegram tidak mengenali permintaan ini.'),
            $status === 409 => TelegramResult::failure($status, 'Webhook sudah terdaftar — getUpdates tidak bisa dipakai bersamaan.'),
            $status === 429 => TelegramResult::failure(
                $status,
                'Batas laju Telegram tercapai, coba lagi nanti.',
                rateLimited: true,
                retryAfter: $retryAfter,
            ),
            default => TelegramResult::failure(
                $status,
                $description !== null && $description !== '' ? $description : "Telegram mengembalikan status {$status}.",
            ),
        };
    }
}
