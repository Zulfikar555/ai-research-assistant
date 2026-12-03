<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeSavedPaper;
use App\Jobs\NotifyTelegramAnalysisJob;
use App\Jobs\TelegramSearchJob;
use App\Models\BotChat;
use App\Models\BotMessage;
use App\Models\BotSetting;
use App\Models\Paper;
use App\Models\PaperAnalysis;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use App\Services\AcademicSearch\AcademicSearchService;
use App\Services\AiAnalysis\LlmClient;
use App\Services\Mendeley\MendeleyClientInterface;
use App\Services\Telegram\TelegramClientInterface;
use App\Services\Telegram\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeLlmClient;
use Tests\Support\FakeMendeleyClient;
use Tests\Support\FakeTelegramClient;
use Tests\TestCase;

class TelegramTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT_ID = '6556433767';

    private const ABSTRACT = 'Penelitian ini memakai survei daring terhadap 120 mahasiswa. '
        .'Hasilnya menunjukkan akurasi meningkat 12% setelah intervensi. '
        .'Keterbatasan penelitian ini adalah sampel hanya dari satu universitas.';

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
            'abstract' => self::ABSTRACT,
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
    private function update(int $id, string $chatId, string $text, array $from = []): array
    {
        return [
            'update_id' => $id,
            'message' => [
                'message_id' => $id,
                'from' => array_merge([
                    'id' => 111, 'is_bot' => false, 'first_name' => 'Test', 'username' => 'tester',
                ], $from),
                'chat' => [
                    'id' => (int) $chatId, 'type' => 'private', 'first_name' => 'Test', 'username' => 'tester',
                ],
                'date' => time(),
                'text' => $text,
            ],
        ];
    }

    private function validReply(): string
    {
        return json_encode([
            'summary' => 'Paper ini memakai survei daring terhadap 120 mahasiswa dan menemukan akurasi meningkat 12% setelah intervensi.',
            'methods' => [
                ['claim' => 'Penelitian memakai survei daring.', 'evidence' => 'memakai survei daring terhadap 120 mahasiswa'],
            ],
            'sample' => [
                ['claim' => 'Sampel penelitian 120 mahasiswa.', 'evidence' => 'terhadap 120 mahasiswa'],
            ],
            'results' => [
                ['claim' => 'Akurasi meningkat 12% setelah intervensi.', 'evidence' => 'akurasi meningkat 12% setelah intervensi'],
            ],
            'limitations' => [
                ['claim' => 'Sampel hanya dari satu universitas.', 'evidence' => 'sampel hanya dari satu universitas'],
            ],
            'relevance' => ['score' => 85, 'reason' => 'Topik sesuai dengan topik proyek riset kopi.'],
        ], JSON_UNESCAPED_UNICODE);
    }

    public function test_dashboard_shows_telegram_panel(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $this->bindFake($fake);

        $response = $this->actingAs($ctx['user'])->get(route('dashboard'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('telegram')
            ->where('telegram.bot_username', 'amoeba_agentbot')
            ->where('telegram.bound', false)
        );
    }

    public function test_poll_command_binds_owner_and_advances_offset(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient(updates: [
            $this->update(10, self::CHAT_ID, '/start'),
            $this->update(11, self::CHAT_ID, '/status'),
        ]);
        $this->bindFake($fake);

        $exit = Artisan::call('telegram:poll');

        $this->assertSame(0, $exit);
        $this->assertDatabaseCount('bot_chats', 1);
        $this->assertSame(self::CHAT_ID, BotChat::firstOrFail()->chat_id);
        $this->assertSame('12', BotSetting::get('updates_offset'));
        $this->assertNotNull(BotSetting::get('last_poll_at'));
        // Welcome + status reply.
        $this->assertSame(2, $fake->callsTo('sendMessage'));
        $this->assertSame(2, BotMessage::where('direction', 'in')->count());
    }

    public function test_poll_command_with_no_updates_is_a_noop(): void
    {
        $this->workspaceWithPaper();
        $fake = new FakeTelegramClient(updates: []);
        $this->bindFake($fake);

        $exit = Artisan::call('telegram:poll');

        $this->assertSame(0, $exit);
        $this->assertSame(0, $fake->callsTo('sendMessage'));
        $this->assertNull(BotSetting::get('updates_offset'));
        $this->assertNotNull(BotSetting::get('last_poll_at'));
    }

    public function test_webhook_requires_secret_and_handles_start(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $this->bindFake($fake);

        // Secret not configured at all.
        $this->postJson(route('telegram.webhook'), $this->update(1, self::CHAT_ID, '/start'))
            ->assertNotFound();

        config(['telegram.webhook_secret' => 's3cret']);

        // Wrong secret.
        $this->postJson(
            route('telegram.webhook'),
            $this->update(1, self::CHAT_ID, '/start'),
            ['X-Telegram-Bot-Api-Secret-Token' => 'salah']
        )->assertForbidden();

        // Right secret binds the owner.
        $this->postJson(
            route('telegram.webhook'),
            $this->update(1, self::CHAT_ID, '/start'),
            ['X-Telegram-Bot-Api-Secret-Token' => 's3cret']
        )->assertOk()->assertJson(['ok' => true]);

        $this->assertDatabaseCount('bot_chats', 1);

        // Invalid body.
        $this->postJson(
            route('telegram.webhook'),
            ['nope' => true],
            ['X-Telegram-Bot-Api-Secret-Token' => 's3cret']
        )->assertUnprocessable();
    }

    public function test_search_job_sends_summary_with_link(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        BotChat::factory()->for($ctx['user'])->create(['chat_id' => self::CHAT_ID]);

        $stub = new class extends AcademicSearchService
        {
            public function __construct() {}

            public function search(array $criteria): array
            {
                return [
                    'results' => [
                        [
                            'title' => 'Machine Learning untuk Pendidikan',
                            'year' => 2024,
                            'authors' => ['Siti Aminah', 'Budi Santoso'],
                            'source' => 'Journal of Research Automation',
                            'doi' => '10.1000/ml.2024',
                        ],
                        [
                            'title' => 'Deep Learning di Kelas',
                            'year' => 2023,
                            'authors' => ['Dewi Lestari'],
                            'source' => 'AI in Education',
                            'doi' => null,
                        ],
                    ],
                    'errors' => ['openalex' => 'rate limited'],
                    'providers' => [],
                    'total' => 2,
                ];
            }
        };
        $this->app->instance(AcademicSearchService::class, $stub);

        (new TelegramSearchJob($ctx['user']->id, $ctx['project']->id, self::CHAT_ID, 'machine learning'))
            ->handle($stub, $service);

        $texts = $fake->sentTexts();
        $this->assertCount(1, $texts);
        $this->assertStringContainsString('Machine Learning untuk Pendidikan', $texts[0]);
        $this->assertStringContainsString('2 hasil', $texts[0]);
        $this->assertStringContainsString('Sebagian sumber gagal', $texts[0]);
        $this->assertStringContainsString("/projects/{$ctx['project']->id}/search?q=", $texts[0]);
        // No PDF, no file — only text + link.
        $this->assertStringNotContainsString('.pdf', $texts[0]);
    }

    public function test_search_job_skips_unbound_chat(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);

        $stub = new class extends AcademicSearchService
        {
            public function __construct() {}

            public function search(array $criteria): array
            {
                return ['results' => [], 'errors' => [], 'providers' => [], 'total' => 0];
            }
        };

        (new TelegramSearchJob($ctx['user']->id, $ctx['project']->id, self::CHAT_ID, 'kopi'))
            ->handle($stub, $service);

        $this->assertSame(0, $fake->callsTo('sendMessage'));
    }

    public function test_notify_job_sends_done_and_failed_messages(): void
    {
        $ctx = $this->workspaceWithPaper();
        $fake = new FakeTelegramClient();
        $service = $this->bindFake($fake);
        BotChat::factory()->for($ctx['user'])->create(['chat_id' => self::CHAT_ID]);

        $done = PaperAnalysis::factory()->for($ctx['saved'], 'savedPaper')->create([
            'status' => 'done',
            'summary' => 'Ringkasan analisis selesai.',
            'relevance_score' => 90,
            'requested_via' => 'telegram',
            'notify_chat_id' => self::CHAT_ID,
        ]);
        (new NotifyTelegramAnalysisJob($done->id))->handle($service);
        $this->assertStringContainsString('Analisis selesai', $fake->sentTexts()[0]);

        $failed = PaperAnalysis::factory()->for($ctx['saved'], 'savedPaper')->create([
            'status' => 'failed',
            'error_message' => 'LLM tidak tersedia.',
            'requested_via' => 'telegram',
            'notify_chat_id' => self::CHAT_ID,
        ]);
        (new NotifyTelegramAnalysisJob($failed->id))->handle($service);
        $this->assertStringContainsString('Analisis gagal', $fake->sentTexts()[1]);

        // Not terminal yet: no message.
        $queued = PaperAnalysis::factory()->for($ctx['saved'], 'savedPaper')->create([
            'status' => 'queued',
            'requested_via' => 'telegram',
            'notify_chat_id' => self::CHAT_ID,
        ]);
        (new NotifyTelegramAnalysisJob($queued->id))->handle($service);
        $this->assertCount(2, $fake->sentTexts());
    }

    public function test_completed_telegram_analysis_dispatches_notification_job(): void
    {
        $ctx = $this->workspaceWithPaper();
        // Bind the fake LLM BEFORE resolving TelegramService: the
        // LiteratureAnalysisService singleton captures LlmClient at build.
        $this->app->bind(LlmClient::class, fn () => new FakeLlmClient([$this->validReply()]));
        $this->bindFake(new FakeTelegramClient());
        BotChat::factory()->for($ctx['user'])->create(['chat_id' => self::CHAT_ID]);

        Queue::fake([NotifyTelegramAnalysisJob::class]);

        $analysis = PaperAnalysis::factory()->for($ctx['saved'], 'savedPaper')->create([
            'status' => 'queued',
            'input_scope' => 'abstract',
            'requested_via' => 'telegram',
            'notify_chat_id' => self::CHAT_ID,
        ]);

        AnalyzeSavedPaper::dispatch($analysis->id);

        // Job runs inline (sync driver); notification job is queued.
        $this->assertSame('done', $analysis->fresh()->status);
        Queue::assertPushed(NotifyTelegramAnalysisJob::class, fn ($job) => $job->analysisId === $analysis->id);
    }

    public function test_web_analysis_does_not_dispatch_notification_job(): void
    {
        $ctx = $this->workspaceWithPaper();
        // Bind the fake LLM BEFORE resolving TelegramService (see above).
        $this->app->bind(LlmClient::class, fn () => new FakeLlmClient([$this->validReply()]));
        $this->bindFake(new FakeTelegramClient());

        Queue::fake([NotifyTelegramAnalysisJob::class]);

        $analysis = PaperAnalysis::factory()->for($ctx['saved'], 'savedPaper')->create([
            'status' => 'queued',
            'input_scope' => 'abstract',
            'requested_via' => 'web',
            'notify_chat_id' => null,
        ]);

        AnalyzeSavedPaper::dispatch($analysis->id);

        $this->assertSame('done', $analysis->fresh()->status);
        Queue::assertNotPushed(NotifyTelegramAnalysisJob::class);
    }
}
