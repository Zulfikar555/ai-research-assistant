<?php

namespace App\Services\Telegram;

use App\Jobs\AnalyzeSavedPaper;
use App\Jobs\TelegramSearchJob;
use App\Models\BotChat;
use App\Models\BotMessage;
use App\Models\BotSetting;
use App\Models\Paper;
use App\Models\PaperAnalysis;
use App\Models\SavedPaper;
use App\Models\User;
use App\Services\AcademicSearch\PaperNormalizer;
use App\Services\AiAnalysis\LiteratureAnalysisService;
use App\Services\Mendeley\MendeleyService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Telegram bot orchestrator (Fase 9). The bot shares the web app's backend
 * and services: journal search, AI analysis and Mendeley status are the
 * same code the website uses — Telegram is only another interface.
 *
 * Owner model (single-user app): the FIRST registered app user is the
 * owner. The first /start from a private chat binds that chat to the
 * owner; any later /start from another chat is refused. Until a chat is
 * bound, only /start is answered — every other message from a stranger
 * gets a short refusal and nothing else (no data leaks).
 *
 * The bot NEVER sends a PDF (there is no sendDocument path at all) and
 * never dumps long text: replies are short, and long results arrive as
 * a link to the web workspace.
 */
class TelegramService
{
    /** @var list<string> Chat ids already welcomed in this poll batch. */
    private array $welcomedThisBatch = [];

    public function __construct(
        private readonly TelegramClientInterface $client,
        private readonly LiteratureAnalysisService $analysisService,
        private readonly MendeleyService $mendeley,
    ) {}

    /** Reset per-batch state. Called by the poll command before a pass. */
    public function beginBatch(): void
    {
        $this->welcomedThisBatch = [];
    }

    /** The app's (first) user is the bot owner. Null when no user exists yet. */
    public function ownerUser(): ?User
    {
        return User::orderBy('id')->first();
    }

    public function boundChat(User $user): ?BotChat
    {
        return BotChat::where('user_id', $user->id)->first();
    }

    /**
     * Dashboard summary. Bot identity is cached for one hour so the
     * dashboard never waits on a live Telegram call.
     *
     * @return array<string, mixed>
     */
    public function statusSummary(User $user): array
    {
        $binding = $this->boundChat($user);

        return [
            'bot_username' => (string) config('telegram.bot_username', 'amoeba_agentbot'),
            'bot' => $this->botIdentity(),
            'bound' => $binding !== null,
            'chat' => $binding !== null ? $binding->only([
                'chat_id', 'first_name', 'username', 'bound_at', 'last_seen_at',
            ]) : null,
            'last_poll_at' => BotSetting::get('last_poll_at'),
            'last_poll_error' => BotSetting::get('last_poll_error'),
            'webhook_configured' => (string) config('telegram.webhook_secret', '') !== '',
        ];
    }

    /** @return array{ok: bool, id?: int, first_name?: string, username?: string, error?: string} */
    public function botIdentity(bool $fresh = false): array
    {
        $key = 'telegram:bot_identity';

        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, 3600, function (): array {
            $result = $this->client->getMe();

            if (! $result->ok || ! is_array($result->data)) {
                return ['ok' => false, 'error' => $result->error ?? 'Bot Telegram tidak dapat dihubungi.'];
            }

            return [
                'ok' => true,
                'id' => (int) ($result->data['id'] ?? 0),
                'first_name' => (string) ($result->data['first_name'] ?? ''),
                'username' => (string) ($result->data['username'] ?? ''),
            ];
        });
    }

    /**
     * Route one raw Telegram update. Only text messages in private chats
     * get service; everything else is logged and skipped (the poller
     * still advances the offset past it).
     */
    public function handleUpdate(array $update): void
    {
        $message = $update['message'] ?? null;

        if (! is_array($message)) {
            Log::info('telegram.update_skipped', ['update_id' => $update['update_id'] ?? null, 'reason' => 'not_a_message']);

            return;
        }

        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $chatId = (string) ($chat['id'] ?? '');
        $chatType = (string) ($chat['type'] ?? 'private');

        if ($chatId === '') {
            return;
        }

        $from = is_array($message['from'] ?? null) ? $message['from'] : [];

        if (($from['is_bot'] ?? false) === true) {
            $this->logMessage(null, $chatId, 'in', null, null, null, 'skipped', 'pesan dari bot');

            return;
        }

        $text = (string) ($message['text'] ?? '');
        $messageId = isset($message['message_id']) ? (int) $message['message_id'] : null;
        $parsed = $this->parseCommand($text);

        $owner = $this->ownerUser();
        $binding = BotChat::where('chat_id', $chatId)->first();
        $userId = $binding !== null ? (int) $binding->user_id : ($owner !== null ? (int) $owner->id : null);

        $this->logMessage($userId, $chatId, 'in', $parsed['command'], $text, $messageId, 'received');

        if ($chatType !== 'private') {
            $this->sendToChat(
                $chatId,
                'Bot ini hanya melayani chat pribadi pemiliknya.',
                $owner,
                'refused'
            );
            $this->logMessage($userId, $chatId, 'in', $parsed['command'], $text, $messageId, 'refused', 'bukan chat pribadi');

            return;
        }

        if ($owner === null) {
            $this->sendToChat(
                $chatId,
                'Belum ada akun di aplikasi web AI Research Assistant. Buat akun dulu di website, lalu kirim /start lagi.',
                null,
                'start'
            );

            return;
        }

        if ($parsed['command'] === 'start') {
            $this->handleStart($owner, $chatId, $from, $binding);

            return;
        }

        if ($binding === null || (int) $binding->user_id !== (int) $owner->id) {
            $this->sendToChat(
                $chatId,
                'Maaf, bot ini hanya melayani pemiliknya.',
                $owner,
                'refused'
            );
            $this->logMessage($userId, $chatId, 'in', $parsed['command'], $text, $messageId, 'refused', 'chat belum terhubung');

            return;
        }

        $binding->update(['last_seen_at' => now()]);

        match ($parsed['command']) {
            'help' => $this->replyHelp($chatId, $owner),
            'search' => $this->handleSearch($owner, $chatId, $parsed['args']),
            'analyze' => $this->handleAnalyze($owner, $chatId, $parsed['args']),
            'status' => $this->handleStatus($owner, $chatId),
            null => $this->replyHint($chatId, $owner),
            default => $this->sendToChat(
                $chatId,
                "Perintah tidak dikenal. Ketik /help untuk daftar perintah.",
                $owner,
                $parsed['command']
            ),
        };
    }

    /**
     * One polling pass: fetch updates from the stored offset, handle each,
     * advance the offset past each update after handling it. A poison
     * update (handler throws) is logged and skipped so one bad update can
     * never block the queue. Returns stats for the command / tests.
     *
     * @return array{ok: bool, handled: int, count: int, last_update_id: ?int, error?: ?string}
     */
    public function pollOnce(int $timeout = 0): array
    {
        $this->beginBatch();

        $offsetRaw = BotSetting::get('updates_offset');
        $offset = $offsetRaw !== null && ctype_digit($offsetRaw) ? (int) $offsetRaw : null;

        $result = $this->client->getUpdates($offset, $timeout);

        if (! $result->ok || ! is_array($result->data)) {
            BotSetting::set('last_poll_error', $result->error ?? 'getUpdates gagal');
            Log::warning('telegram.poll_failed', [
                'error' => $result->error,
                'rate_limited' => $result->rateLimited,
            ]);

            return ['ok' => false, 'handled' => 0, 'count' => 0, 'last_update_id' => null, 'error' => $result->error];
        }

        BotSetting::set('last_poll_error', '');

        $updates = $result->data;
        $handled = 0;
        $lastId = null;

        foreach ($updates as $update) {
            if (! is_array($update) || ! isset($update['update_id'])) {
                continue;
            }

            $updateId = (int) $update['update_id'];

            try {
                $this->handleUpdate($update);
                $handled++;
            } catch (\Throwable $exception) {
                Log::error('telegram.update_failed', [
                    'update_id' => $updateId,
                    'message' => $exception->getMessage(),
                ]);
            }

            // Advance past this update either way (handled or poison).
            BotSetting::set('updates_offset', (string) ($updateId + 1));
            $lastId = $updateId;
        }

        BotSetting::set('last_poll_at', now()->toIso8601String());

        return ['ok' => true, 'handled' => $handled, 'count' => count($updates), 'last_update_id' => $lastId];
    }

    /**
     * Send a message to a chat and log it. Replies are truncated to the
     * configured cap (Telegram allows 4096 chars) — long results are
     * links to the web workspace, never dumped text.
     */
    public function sendToChat(string $chatId, string $text, ?User $user = null, ?string $command = null): TelegramResult
    {
        $text = $this->truncate($text, max(100, (int) config('telegram.max_reply_chars', 3800)));

        $result = $this->client->sendMessage($chatId, $text);

        $messageId = null;
        if ($result->ok && is_array($result->data) && isset($result->data['message_id'])) {
            $messageId = (int) $result->data['message_id'];
        }

        $this->logMessage(
            $user !== null ? (int) $user->id : null,
            $chatId,
            'out',
            $command,
            $text,
            $messageId,
            $result->ok ? 'sent' : 'failed',
            $result->ok ? null : $result->error,
        );

        if (! $result->ok) {
            Log::warning('telegram.send_failed', ['chat_id' => $chatId, 'error' => $result->error]);
        }

        return $result;
    }

    /** Send to the owner's bound chat. Fails honestly when nothing is bound. */
    public function sendToOwner(User $user, string $text, ?string $command = null): TelegramResult
    {
        $binding = $this->boundChat($user);

        if ($binding === null) {
            return TelegramResult::failure(null, 'Belum ada chat Telegram yang terhubung.');
        }

        return $this->sendToChat($binding->chat_id, $text, $user, $command);
    }

    /**
     * Notify the chat that requested an analysis, once it reaches a
     * terminal state. Only sends when the chat is still the bound owner
     * chat — an unbound chat never receives anything.
     */
    public function notifyAnalysisDone(PaperAnalysis $analysis): void
    {
        $chatId = (string) ($analysis->notify_chat_id ?? '');

        if ($chatId === '') {
            return;
        }

        $binding = BotChat::where('chat_id', $chatId)->first();

        if ($binding === null) {
            Log::info('telegram.notify_skipped', ['analysis_id' => $analysis->id, 'reason' => 'chat_unbound']);

            return;
        }

        $saved = $analysis->savedPaper;
        $paper = $saved->paper;
        $url = $this->workspaceUrl("/projects/{$saved->project_id}/papers/{$saved->id}/analyses/{$analysis->id}");

        if ($analysis->status === 'done') {
            $summary = $this->truncate(trim((string) ($analysis->summary ?? '')), 1200);
            $text = "Analisis selesai: \"{$paper->title}\"\n"
                ."Relevansi: ".($analysis->relevance_score ?? '-')."/100\n\n"
                .$summary."\n\nLihat lengkap: {$url}";
        } else {
            $text = "Analisis gagal: \"{$paper->title}\"\n"
                .($analysis->error_message ?? 'Terjadi kesalahan.')."\n\nLihat detail: {$url}";
        }

        $this->sendToChat($chatId, $text, $binding->user, 'analyze');
    }

    public function workspaceUrl(string $path): string
    {
        return rtrim((string) config('app.url', 'http://localhost'), '/').$path;
    }

    /** @return array{command: ?string, args: string} */
    private function parseCommand(string $text): array
    {
        $text = trim($text);

        if (! str_starts_with($text, '/')) {
            return ['command' => null, 'args' => $text];
        }

        $first = strtok($text, " \t\n") ?: '';
        $command = strtolower((string) preg_replace('/@.+$/', '', ltrim($first, '/')));
        $args = trim((string) substr($text, strlen($first)));

        return ['command' => $command !== '' ? $command : null, 'args' => $args];
    }

    private function handleStart(User $owner, string $chatId, array $from, ?BotChat $binding): void
    {
        $existing = BotChat::where('user_id', $owner->id)->first();

        if ($existing !== null && $existing->chat_id !== $chatId) {
            $this->sendToChat(
                $chatId,
                'Bot ini sudah terhubung ke chat Telegram lain. Satu bot hanya melayani satu chat pemilik.',
                $owner,
                'start'
            );
            $this->logMessage((int) $owner->id, $chatId, 'in', 'start', '/start', null, 'refused', 'sudah terhubung ke chat lain');

            return;
        }

        $firstName = (string) ($from['first_name'] ?? '');
        $username = isset($from['username']) ? (string) $from['username'] : null;

        if ($existing !== null) {
            $existing->update([
                'first_name' => $firstName !== '' ? $firstName : $existing->first_name,
                'username' => $username,
                'last_seen_at' => now(),
            ]);

            // Same chat tapping /start repeatedly: answer once per batch.
            if (! in_array($chatId, $this->welcomedThisBatch, true)) {
                $this->welcomedThisBatch[] = $chatId;
                $this->sendToChat($chatId, $this->welcomeText(true), $owner, 'start');
            }

            return;
        }

        BotChat::create([
            'user_id' => $owner->id,
            'chat_id' => $chatId,
            'chat_type' => 'private',
            'first_name' => $firstName !== '' ? $firstName : null,
            'username' => $username,
            'bound_at' => now(),
            'last_seen_at' => now(),
        ]);

        $this->welcomedThisBatch[] = $chatId;
        $this->sendToChat($chatId, $this->welcomeText(false), $owner, 'start');
    }

    private function welcomeText(bool $returning): string
    {
        $hello = $returning ? 'Selamat datang kembali!' : 'Halo! Bot AI Research Assistant sudah terhubung ke akunmu.';

        return $hello."\n\nPerintah yang tersedia:\n"
            ."/search <topik> — cari jurnal\n"
            ."/analyze <DOI atau nomor paper> — analisis paper tersimpan\n"
            ."/status — ringkasan proyek dan koneksi\n"
            ."/help — daftar perintah\n\n"
            .'Hasil panjang saya kirim sebagai tautan ke workspace web.';
    }

    private function replyHelp(string $chatId, User $owner): void
    {
        $this->sendToChat($chatId, $this->welcomeText(false), $owner, 'help');
    }

    private function replyHint(string $chatId, User $owner): void
    {
        $this->sendToChat(
            $chatId,
            "Saya hanya mengerti perintah. Coba /search <topik> untuk mencari jurnal, atau /help untuk daftar perintah.",
            $owner,
            null
        );
    }

    private function handleSearch(User $owner, string $chatId, string $args): void
    {
        $query = trim($args);

        if (mb_strlen($query) < 2 || mb_strlen($query) > 300) {
            $this->sendToChat(
                $chatId,
                "Pakai: /search <topik, minimal 2 karakter>.\nContoh: /search machine learning untuk pendidikan",
                $owner,
                'search'
            );

            return;
        }

        $project = $owner->researchProjects()->where('status', 'active')->latest('updated_at')->first()
            ?? $owner->researchProjects()->latest('updated_at')->first();

        if ($project === null) {
            $this->sendToChat(
                $chatId,
                'Belum ada proyek penelitian. Buat dulu di web: '.$this->workspaceUrl('/dashboard'),
                $owner,
                'search'
            );

            return;
        }

        TelegramSearchJob::dispatch($owner->id, $project->id, $chatId, $query);

        $this->sendToChat(
            $chatId,
            "Mencari jurnal tentang \"{$query}\" di proyek \"{$project->title}\" — hasilnya saya kirim di sini.",
            $owner,
            'search'
        );
    }

    private function handleAnalyze(User $owner, string $chatId, string $args): void
    {
        $arg = trim($args);

        if ($arg === '') {
            $this->sendToChat(
                $chatId,
                "Pakai: /analyze <DOI atau nomor paper tersimpan>.\nContoh: /analyze 10.1038/nature12373",
                $owner,
                'analyze'
            );

            return;
        }

        $saved = null;

        if (ctype_digit($arg)) {
            $saved = SavedPaper::where('id', (int) $arg)
                ->whereHas('project', fn ($q) => $q->where('user_id', $owner->id))
                ->with('paper')
                ->first();
        }

        if ($saved === null) {
            $doi = PaperNormalizer::doi($arg);

            if ($doi !== null) {
                $paper = Paper::where('doi', $doi)->first();

                if ($paper !== null) {
                    $saved = SavedPaper::where('paper_id', $paper->id)
                        ->whereHas('project', fn ($q) => $q->where('user_id', $owner->id))
                        ->with('paper')
                        ->latest()
                        ->first();
                }
            }
        }

        if ($saved === null) {
            $this->sendToChat(
                $chatId,
                "Paper tidak ditemukan di workspace. Simpan dulu papernya lewat web, lalu kirim /analyze <DOI>.\nWorkspace: ".$this->workspaceUrl('/dashboard'),
                $owner,
                'analyze'
            );

            return;
        }

        $running = $saved->analyses()->whereIn('status', ['queued', 'running'])->latest()->first();

        if ($running !== null) {
            $this->sendToChat(
                $chatId,
                "Analisis paper \"{$saved->paper->title}\" sudah berjalan (status: {$running->status}). Saya kirim hasilnya di sini kalau selesai.",
                $owner,
                'analyze'
            );

            return;
        }

        $analysis = PaperAnalysis::create([
            'saved_paper_id' => $saved->id,
            'input_scope' => $this->analysisService->inputScope($saved->paper),
            'status' => 'queued',
            'requested_via' => 'telegram',
            'notify_chat_id' => $chatId,
        ]);

        AnalyzeSavedPaper::dispatch($analysis->id);

        $this->sendToChat(
            $chatId,
            "Analisis dimulai untuk \"{$saved->paper->title}\" (sumber: {$analysis->input_scope}). Saya kirim ringkasannya di sini kalau selesai.",
            $owner,
            'analyze'
        );
    }

    private function handleStatus(User $owner, string $chatId): void
    {
        $projects = $owner->researchProjects()->count();
        $saved = SavedPaper::whereHas('project', fn ($q) => $q->where('user_id', $owner->id))->count();
        $done = PaperAnalysis::whereHas('savedPaper.project', fn ($q) => $q->where('user_id', $owner->id))
            ->where('status', 'done')->count();
        $running = PaperAnalysis::whereHas('savedPaper.project', fn ($q) => $q->where('user_id', $owner->id))
            ->whereIn('status', ['queued', 'running'])->count();
        $mendeley = $this->mendeley->isConnected($owner) ? 'terhubung' : 'belum terhubung';
        $lastPoll = BotSetting::get('last_poll_at') ?? 'belum pernah';

        $text = "Status AI Research Assistant\n\n"
            ."Proyek: {$projects}\n"
            ."Paper tersimpan: {$saved}\n"
            ."Analisis selesai: {$done}\n"
            ."Analisis berjalan: {$running}\n"
            ."Mendeley: {$mendeley}\n"
            ."Polling Telegram terakhir: {$lastPoll}\n\n"
            .'Workspace: '.$this->workspaceUrl('/dashboard');

        $this->sendToChat($chatId, $text, $owner, 'status');
    }

    private function truncate(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        return mb_substr($text, 0, max(0, $max - 3)).'...';
    }

    private function logMessage(
        ?int $userId,
        string $chatId,
        string $direction,
        ?string $command,
        ?string $text,
        ?int $telegramMessageId,
        string $status,
        ?string $error = null,
    ): BotMessage {
        return BotMessage::create([
            'user_id' => $userId,
            'chat_id' => $chatId,
            'direction' => $direction,
            'command' => $command !== null && $command !== '' ? mb_substr($command, 0, 50) : null,
            'text' => $text !== null && $text !== '' ? mb_substr($text, 0, 1000) : null,
            'telegram_message_id' => $telegramMessageId,
            'status' => $status,
            'error' => $error !== null ? mb_substr($error, 0, 500) : null,
        ]);
    }
}
