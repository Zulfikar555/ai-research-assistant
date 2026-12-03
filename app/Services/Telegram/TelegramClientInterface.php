<?php

namespace App\Services\Telegram;

/**
 * Telegram Bot API boundary. The implementation runs the verified helper
 * (ProcessTelegramClient); tests swap in a scripted fake. getUpdates
 * WITHOUT an offset only peeks — updates stay queued. Passing an offset
 * consumes every update with a lower id, so callers must only advance
 * the offset after the updates have been processed and stored.
 */
interface TelegramClientInterface
{
    /** Bot identity (id, first_name, username). */
    public function getMe(): TelegramResult;

    /**
     * @return TelegramResult with data = list of raw Telegram updates.
     */
    public function getUpdates(?int $offset = null, int $timeout = 0): TelegramResult;

    /** @return TelegramResult with data = the sent message (incl. message_id). */
    public function sendMessage(string $chatId, string $text): TelegramResult;

    public function deleteMessage(string $chatId, int $messageId): TelegramResult;

    public function setWebhook(string $url, ?string $secretToken = null, bool $dropPendingUpdates = false): TelegramResult;

    public function deleteWebhook(bool $dropPendingUpdates = false): TelegramResult;

    public function getWebhookInfo(): TelegramResult;
}
