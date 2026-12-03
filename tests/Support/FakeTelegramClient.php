<?php

namespace Tests\Support;

use App\Services\Telegram\TelegramClientInterface;
use App\Services\Telegram\TelegramResult;

/** Scripted fake for the Telegram Bot API boundary. Records every call. */
class FakeTelegramClient implements TelegramClientInterface
{
    /** @var list<array{method: string, args: mixed}> */
    public array $calls = [];

    /** @param  array<string, mixed>|null  $me */
    public function __construct(
        public ?array $me = ['id' => 9225338230, 'first_name' => 'Ambatukam', 'username' => 'amoeba_agentbot'],
        /** @var list<array<string, mixed>> */
        public array $updates = [],
        /** @var array<string, mixed>|null */
        public ?array $sendMessage = ['message_id' => 1],
        public ?TelegramResult $meError = null,
        public ?TelegramResult $updatesError = null,
        public ?TelegramResult $sendError = null,
        public ?TelegramResult $deleteError = null,
    ) {}

    public function getMe(): TelegramResult
    {
        $this->calls[] = ['method' => 'getMe', 'args' => null];

        return $this->meError ?? TelegramResult::success(200, $this->me);
    }

    public function getUpdates(?int $offset = null, int $timeout = 0): TelegramResult
    {
        $this->calls[] = ['method' => 'getUpdates', 'args' => [$offset, $timeout]];

        if ($this->updatesError !== null) {
            return $this->updatesError;
        }

        $list = $this->updates;

        if ($offset !== null) {
            $list = array_values(array_filter(
                $list,
                fn ($update) => ((int) ($update['update_id'] ?? 0)) >= $offset
            ));
        }

        return TelegramResult::success(200, $list);
    }

    public function sendMessage(string $chatId, string $text): TelegramResult
    {
        $this->calls[] = ['method' => 'sendMessage', 'args' => [$chatId, $text]];

        return $this->sendError ?? TelegramResult::success(200, $this->sendMessage);
    }

    public function deleteMessage(string $chatId, int $messageId): TelegramResult
    {
        $this->calls[] = ['method' => 'deleteMessage', 'args' => [$chatId, $messageId]];

        return $this->deleteError ?? TelegramResult::success(200, ['deleted' => true]);
    }

    public function setWebhook(string $url, ?string $secretToken = null, bool $dropPendingUpdates = false): TelegramResult
    {
        $this->calls[] = ['method' => 'setWebhook', 'args' => [$url, $secretToken, $dropPendingUpdates]];

        return TelegramResult::success(200, true);
    }

    public function deleteWebhook(bool $dropPendingUpdates = false): TelegramResult
    {
        $this->calls[] = ['method' => 'deleteWebhook', 'args' => [$dropPendingUpdates]];

        return TelegramResult::success(200, true);
    }

    public function getWebhookInfo(): TelegramResult
    {
        $this->calls[] = ['method' => 'getWebhookInfo', 'args' => null];

        return TelegramResult::success(200, ['url' => '']);
    }

    public function callsTo(string $method): int
    {
        return count(array_filter($this->calls, fn ($call) => $call['method'] === $method));
    }

    /** @return list<string> Texts sent via sendMessage, in order. */
    public function sentTexts(): array
    {
        $texts = [];

        foreach ($this->calls as $call) {
            if ($call['method'] === 'sendMessage') {
                $texts[] = (string) ($call['args'][1] ?? '');
            }
        }

        return $texts;
    }
}
