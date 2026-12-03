<?php

namespace Tests\Unit;

use App\Jobs\AnalyzeSavedPaper;
use App\Jobs\TelegramSearchJob;
use App\Models\BotChat;
use App\Models\BotMessage;
use App\Models\BotSetting;
use App\Models\Paper;
use App\Models\PaperAnalysis;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use App\Services\AiAnalysis\LlmClient;
use App\Services\Mendeley\MendeleyClientInterface;
use App\Services\Telegram\TelegramClientInterface;
use App\Services\Telegram\TelegramResult;
use App\Services\Telegram\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeLlmClient;
use Tests\Support\FakeMendeleyClient;
use Tests\Support\FakeTelegramClient;
use Tests\TestCase;

class TelegramServiceTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT_ID = '6556433767';

    private const OTHER_CHAT_ID = '777000111';

    /** @return array{user: User, project: ResearchProject, paper: Paper, saved: SavedPaper} */
    private function workspaceWithPaper(): array
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create(['title' => 'Riset Kopi']);

        $paper = Paper::factory()->create([
            'doi' => '10.1000/abc.123',
            'title' => 'Survei Daring dan Akurasi Belajar',
            'title_key' => 'surveidaringdanakurasibelajar',
            'authors' => ['Siti Aminah'],
            'year' => 2024,
            'publisher' => 'Example Publisher',
            'source' => 'Journal of Research Automation',
            'abstract' => 'Penelitian ini memakai survei daring terhadap 120 mahasiswa. Hasilnya menunjukkan akurasi meningkat 12% setelah intervensi.',
            'pdf_url' => null,
            'pdf_status' => 'unavailable',
            'open_access' => false,
        ]);

        $saved = SavedPaper::factory()->for($project, 'project')->for($paper, 'paper')->create();

        return ['user' => $user, 'project' => $project, 'paper' => $paper, 'saved' => $saved];
    }

    private function bindFake(FakeTelegramClient $fake): TelegramService
    {
        $this->app->instance(TelegramClientInterface::class, $fake);
        $this->app->instance(MendeleyClientInterface::class, new FakeMendeleyClient());

        return $this->app->make(TelegramService::class);
    }

    /** @param  array<string, mixed>  $from */
    private function update(int $id, string $chatId, string $text, array $from = [], string $chatType = 'private'): array
    {
        return [
            'update_id' => $id,
            'message' => [
                'message_id' => $id,
                'from' => array_merge([
                    'id' => 111, 'is_bot' => false, 'first_name' => 'Test', 'username' => 'tester',
                ], $from),
                'chat' => [
                    'id' => (int) $chatId, 'type' => $chatType, 'first_name' => 'Test', 'username' => 'tester',
                ],
                'date' => time(),
                'text' => $text,
            ],
        ];
    }

    private function bindOwner(TelegramService $service, User $user, string $chatId = self::CHAT_ID): BotChat
    {
        $service->handleUpdate($this->update(1, $chatId, '/start'));

        return BotChat::where('chat_id', $chatId)->firstOrFail();
    }

    public function test_start_binds_first_chat_as_owner(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);

        $service->handleUpdate($this->update(1, self::CHAT_ID, '/start'));

        $this->assertDatabaseCount('bot_chats', 1);
        $chat = BotChat::firstOrFail();
        $this->assertSame((int) $ctx['user']->id, (int) $chat->user_id);
        $this->assertSame(self::CHAT_ID, $chat->chat_id);
        $this->assertSame(1, $fake->callsTo('sendMessage'));
        $this->assertStringContainsString('/search', $fake->sentTexts()[0]);
        $this->assertSame(1, BotMessage::where('direction', 'in')->count());
    }

    public function test_start_from_second_chat_is_refused(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);

        $this->bindOwner($service, $ctx['user']);

        $service->handleUpdate($this->update(2, self::OTHER_CHAT_ID, '/start'));

        $this->assertDatabaseCount('bot_chats', 1);
        $this->assertSame(self::CHAT_ID, BotChat::firstOrFail()->chat_id);
        $this->assertStringContainsString('sudah terhubung ke chat Telegram lain', $fake->sentTexts()[1]);
        $this->assertSame(1, BotMessage::where('status', 'refused')->count());
    }

    public function test_repeat_start_in_one_batch_answers_only_once(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);

        $service->beginBatch();
        $service->handleUpdate($this->update(1, self::CHAT_ID, '/start'));
        $service->handleUpdate($this->update(2, self::CHAT_ID, '/start'));
        $service->handleUpdate($this->update(3, self::CHAT_ID, '/start'));

        $this->assertDatabaseCount('bot_chats', 1);
        $this->assertSame(1, $fake->callsTo('sendMessage'));

        $service->beginBatch();
        $service->handleUpdate($this->update(4, self::CHAT_ID, '/start'));
        $this->assertSame(2, $fake->callsTo('sendMessage'));
    }

    public function test_stranger_gets_refusal_and_no_service(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        Queue::fake();

        $this->bindOwner($service, $ctx['user']);

        $service->handleUpdate($this->update(9, self::OTHER_CHAT_ID, '/search kopi'));

        $this->assertStringContainsString('hanya melayani pemiliknya', $fake->sentTexts()[1]);
        Queue::assertNotPushed(TelegramSearchJob::class);
        Queue::assertNotPushed(AnalyzeSavedPaper::class);
    }

    public function test_group_message_is_refused(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);

        $service->handleUpdate($this->update(1, '-12345', '/start', [], 'group'));

        $this->assertDatabaseCount('bot_chats', 0);
        $this->assertStringContainsString('hanya melayani chat pribadi', $fake->sentTexts()[0]);
    }

    public function test_bot_own_message_is_skipped(): void
    {
        $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);

        $service->handleUpdate($this->update(1, self::CHAT_ID, '/start', ['is_bot' => true]));

        $this->assertDatabaseCount('bot_chats', 0);
        $this->assertSame(0, $fake->callsTo('sendMessage'));
    }

    public function test_search_dispatches_job_and_replies(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        Queue::fake();
        $this->bindOwner($service, $ctx['user']);

        $service->handleUpdate($this->update(2, self::CHAT_ID, '/search machine learning'));

        Queue::assertPushed(TelegramSearchJob::class, function ($job) use ($ctx) {
            return $job->projectId === $ctx['project']->id
                && $job->chatId === self::CHAT_ID
                && $job->query === 'machine learning';
        });
        $this->assertStringContainsString('Mencari jurnal tentang', $fake->sentTexts()[1]);
    }

    public function test_search_without_project_asks_to_create_one(): void
    {
        $user = User::factory()->create();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        Queue::fake();
        $this->bindOwner($service, $user);

        $service->handleUpdate($this->update(2, self::CHAT_ID, '/search kopi'));

        Queue::assertNotPushed(TelegramSearchJob::class);
        $this->assertStringContainsString('Belum ada proyek', $fake->sentTexts()[1]);
    }

    public function test_search_with_too_short_query_shows_usage(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        Queue::fake();
        $this->bindOwner($service, $ctx['user']);

        $service->handleUpdate($this->update(2, self::CHAT_ID, '/search x'));

        Queue::assertNotPushed(TelegramSearchJob::class);
        $this->assertStringContainsString('Pakai: /search', $fake->sentTexts()[1]);
    }

    public function test_analyze_by_doi_creates_analysis_and_notifies_later(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        Queue::fake();
        $this->bindOwner($service, $ctx['user']);

        $service->handleUpdate($this->update(2, self::CHAT_ID, '/analyze 10.1000/abc.123'));

        $analysis = PaperAnalysis::firstOrFail();
        $this->assertSame('queued', $analysis->status);
        $this->assertSame('telegram', $analysis->requested_via);
        $this->assertSame(self::CHAT_ID, $analysis->notify_chat_id);
        Queue::assertPushed(AnalyzeSavedPaper::class, fn ($job) => $job->analysisId === $analysis->id);
        $this->assertStringContainsString('Analisis dimulai', $fake->sentTexts()[1]);
    }

    public function test_analyze_by_saved_paper_id(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        Queue::fake();
        $this->bindOwner($service, $ctx['user']);

        $service->handleUpdate($this->update(2, self::CHAT_ID, '/analyze '.$ctx['saved']->id));

        $this->assertSame(1, PaperAnalysis::count());
        $this->assertSame($ctx['saved']->id, PaperAnalysis::firstOrFail()->saved_paper_id);
    }

    public function test_analyze_unknown_doi_replies_not_found(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        Queue::fake();
        $this->bindOwner($service, $ctx['user']);

        $service->handleUpdate($this->update(2, self::CHAT_ID, '/analyze 10.9999/tidak-ada'));

        $this->assertSame(0, PaperAnalysis::count());
        Queue::assertNotPushed(AnalyzeSavedPaper::class);
        $this->assertStringContainsString('tidak ditemukan', $fake->sentTexts()[1]);
    }

    public function test_analyze_running_analysis_is_not_duplicated(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        Queue::fake();
        $this->bindOwner($service, $ctx['user']);

        PaperAnalysis::factory()->for($ctx['saved'], 'savedPaper')->create(['status' => 'running']);

        $service->handleUpdate($this->update(2, self::CHAT_ID, '/analyze 10.1000/abc.123'));

        $this->assertSame(1, PaperAnalysis::count());
        Queue::assertNotPushed(AnalyzeSavedPaper::class);
        $this->assertStringContainsString('sudah berjalan', $fake->sentTexts()[1]);
    }

    public function test_status_reply_contains_counts(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        $this->bindOwner($service, $ctx['user']);

        $service->handleUpdate($this->update(2, self::CHAT_ID, '/status'));

        $text = $fake->sentTexts()[1];
        $this->assertStringContainsString('Proyek: 1', $text);
        $this->assertStringContainsString('Paper tersimpan: 1', $text);
        $this->assertStringContainsString('Mendeley:', $text);
        $this->assertStringContainsString('Workspace:', $text);
    }

    public function test_unknown_command_and_plain_text_get_hint(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        $this->bindOwner($service, $ctx['user']);

        $service->handleUpdate($this->update(2, self::CHAT_ID, '/ngawur'));
        $service->handleUpdate($this->update(3, self::CHAT_ID, 'halo bot'));

        $this->assertStringContainsString('tidak dikenal', $fake->sentTexts()[1]);
        $this->assertStringContainsString('/search', $fake->sentTexts()[2]);
    }

    public function test_notify_analysis_done_sends_summary_and_link(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        $binding = $this->bindOwner($service, $ctx['user']);

        $analysis = PaperAnalysis::factory()->for($ctx['saved'], 'savedPaper')->create([
            'status' => 'done',
            'summary' => 'Ringkasan hasil analisis paper ini.',
            'relevance_score' => 85,
            'requested_via' => 'telegram',
            'notify_chat_id' => self::CHAT_ID,
        ]);

        $service->notifyAnalysisDone($analysis);

        $texts = $fake->sentTexts();
        $this->assertStringContainsString('Analisis selesai', $texts[1]);
        $this->assertStringContainsString('Ringkasan hasil analisis', $texts[1]);
        $this->assertStringContainsString('85/100', $texts[1]);
        $this->assertStringContainsString("/analyses/{$analysis->id}", $texts[1]);
    }

    public function test_notify_analysis_failed_sends_failure_message(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        $this->bindOwner($service, $ctx['user']);

        $analysis = PaperAnalysis::factory()->for($ctx['saved'], 'savedPaper')->create([
            'status' => 'failed',
            'error_message' => 'LLM tidak tersedia.',
            'requested_via' => 'telegram',
            'notify_chat_id' => self::CHAT_ID,
        ]);

        $service->notifyAnalysisDone($analysis);

        $this->assertStringContainsString('Analisis gagal', $fake->sentTexts()[1]);
        $this->assertStringContainsString('LLM tidak tersedia', $fake->sentTexts()[1]);
    }

    public function test_notify_skipped_when_chat_unbound(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);

        $analysis = PaperAnalysis::factory()->for($ctx['saved'], 'savedPaper')->create([
            'status' => 'done',
            'summary' => 'Ringkasan.',
            'requested_via' => 'telegram',
            'notify_chat_id' => self::CHAT_ID,
        ]);

        $service->notifyAnalysisDone($analysis);

        $this->assertSame(0, $fake->callsTo('sendMessage'));
    }

    public function test_poll_once_advances_offset_and_records_last_poll(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient(updates: [
            $this->update(10, self::CHAT_ID, '/start'),
            $this->update(11, self::CHAT_ID, '/status'),
        ]);
        $service = $this->bindFake($fake);

        $stats = $service->pollOnce();

        $this->assertTrue($stats['ok']);
        $this->assertSame(2, $stats['handled']);
        $this->assertSame('12', BotSetting::get('updates_offset'));
        $this->assertNotNull(BotSetting::get('last_poll_at'));
        $this->assertSame('', BotSetting::get('last_poll_error'));
        $this->assertDatabaseCount('bot_chats', 1);
    }

    public function test_poll_once_with_rate_limit_does_not_advance_offset(): void
    {
        $this->workspaceWithPaper();
        $fake = new FakeTelegramClient(updatesError: TelegramResult::failure(429, 'Batas laju Telegram tercapai.', rateLimited: true, retryAfter: 30));
        $service = $this->bindFake($fake);
        BotSetting::set('updates_offset', '10');

        $stats = $service->pollOnce();

        $this->assertFalse($stats['ok']);
        $this->assertSame('10', BotSetting::get('updates_offset'));
        $this->assertNotNull(BotSetting::get('last_poll_error'));
    }

    public function test_bot_identity_is_cached(): void
    {
        $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);

        $first = $service->botIdentity();
        $second = $service->botIdentity();

        $this->assertTrue($first['ok']);
        $this->assertSame('amoeba_agentbot', $first['username']);
        $this->assertSame($first, $second);
        $this->assertSame(1, $fake->callsTo('getMe'));
    }

    public function test_send_failure_is_logged_not_thrown(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient(sendError: TelegramResult::failure(403, 'Forbidden: bot was blocked by the user.'));
        $service = $this->bindFake($fake);
        $this->bindOwner($service, $ctx['user']);
        // The welcome message also fails under this fake (send always
        // errors), so count the delta, not the absolute total.
        $failedBefore = BotMessage::where('direction', 'out')->where('status', 'failed')->count();

        $result = $service->sendToOwner($ctx['user'], 'halo');

        $this->assertFalse($result->ok);
        $this->assertSame($failedBefore + 1, BotMessage::where('direction', 'out')->where('status', 'failed')->count());
    }

    public function test_no_pdf_is_ever_sent(): void
    {
        // The client interface has no file-sending method at all: the
        // bot can only send text and links, never a PDF.
        $methods = get_class_methods(TelegramClientInterface::class);

        $this->assertNotContains('sendDocument', $methods);
        $this->assertNotContains('sendPhoto', $methods);
        $this->assertContains('sendMessage', $methods);
    }
}
