<?php

namespace Tests\Feature;

use App\Models\Paper;
use App\Models\ResearchProject;
use App\Models\SavedPaper;
use App\Models\User;
use App\Services\Mendeley\MendeleyClientInterface;
use App\Services\Telegram\TelegramClientInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\FakeMendeleyClient;
use Tests\Support\FakeTelegramClient;
use Tests\TestCase;

/**
 * Deploy-mode behaviour (EthioDeploy): the poll command refuses to run
 * in webhook mode, and the telegram:webhook command registers/removes
 * the webhook. All Telegram calls go through the fake — no live API.
 */
class TelegramDeployTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(): void
    {
        $user = User::factory()->create();
        $project = ResearchProject::factory()->for($user)->create(['title' => 'Riset Kopi']);
        Paper::factory()->create([
            'doi' => '10.1000/abc.123',
            'title' => 'Survei Daring dan Akurasi Belajar',
            'title_key' => 'surveidaringdanakurasibelajar',
            'authors' => ['Siti Aminah'],
            'year' => 2024,
            'publisher' => 'Example Publisher',
            'source' => 'Journal of Research Automation',
            'abstract' => 'Abstrak singkat.',
            'pdf_url' => null,
            'pdf_status' => 'unavailable',
            'open_access' => false,
        ]);
        SavedPaper::factory()->for($project, 'project')->create();
    }

    private function bindFake(FakeTelegramClient $fake): FakeTelegramClient
    {
        $this->app->instance(TelegramClientInterface::class, $fake);
        $this->app->instance(MendeleyClientInterface::class, new FakeMendeleyClient());

        return $fake;
    }

    public function test_poll_command_refuses_in_webhook_mode(): void
    {
        $this->workspace();
        $fake = $this->bindFake(new FakeTelegramClient(updates: []));
        config()->set('telegram.mode', 'webhook');

        $exit = Artisan::call('telegram:poll');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('webhook', Artisan::output());
        $this->assertSame(0, $fake->callsTo('getUpdates'));
    }

    public function test_poll_command_runs_in_poll_mode(): void
    {
        $this->workspace();
        $fake = $this->bindFake(new FakeTelegramClient(updates: []));
        config()->set('telegram.mode', 'poll');

        $exit = Artisan::call('telegram:poll');

        $this->assertSame(0, $exit);
        $this->assertSame(1, $fake->callsTo('getUpdates'));
    }

    public function test_webhook_command_registers_webhook_with_secret(): void
    {
        $fake = $this->bindFake(new FakeTelegramClient());
        config()->set('app.url', 'https://demo.ethiodeploy.app');
        config()->set('telegram.webhook_secret', 'secret-123');

        $exit = Artisan::call('telegram:webhook');

        $this->assertSame(0, $exit);
        $this->assertSame(1, $fake->callsTo('setWebhook'));
        $this->assertSame(
            ['https://demo.ethiodeploy.app/telegram/webhook', 'secret-123', false],
            $fake->calls[0]['args']
        );
        $this->assertStringContainsString('demo.ethiodeploy.app/telegram/webhook', Artisan::output());
    }

    public function test_webhook_command_refuses_localhost_without_force(): void
    {
        $fake = $this->bindFake(new FakeTelegramClient());
        config()->set('app.url', 'http://localhost');
        config()->set('telegram.webhook_secret', 'secret-123');

        $exit = Artisan::call('telegram:webhook');

        $this->assertSame(1, $exit);
        $this->assertSame(0, $fake->callsTo('setWebhook'));
        $this->assertStringContainsString('localhost', Artisan::output());
    }

    public function test_webhook_command_delete_removes_webhook(): void
    {
        $fake = $this->bindFake(new FakeTelegramClient());
        config()->set('app.url', 'https://demo.ethiodeploy.app');

        $exit = Artisan::call('telegram:webhook', ['--delete' => true]);

        $this->assertSame(0, $exit);
        $this->assertSame(1, $fake->callsTo('deleteWebhook'));
    }
}
