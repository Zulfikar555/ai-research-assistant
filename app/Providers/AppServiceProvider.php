<?php

namespace App\Providers;

use App\Contracts\AcademicSearchProvider;
use App\Services\AiAnalysis\FullTextService;
use App\Services\AiAnalysis\KeywordResearchService;
use App\Services\AiAnalysis\LiteratureAnalysisService;
use App\Services\AiAnalysis\LlmClient;
use App\Services\AiAnalysis\OpenAiCompatibleLlmClient;
use App\Services\AiAnalysis\PdfTextExtractor;
use App\Services\AiAnalysis\QualityChecker;
use App\Services\AiAnalysis\ResearchComparisonService;
use App\Services\AcademicSearch\AcademicApiClient;
use App\Services\AcademicSearch\AcademicSearchService;
use App\Services\AcademicSearch\CrossrefSearchProvider;
use App\Services\AcademicSearch\MetadataValidator;
use App\Services\AcademicSearch\OpenAlexSearchProvider;
use App\Services\AcademicSearch\SemanticScholarSearchProvider;
use App\Services\Mendeley\MendeleyClientFactory;
use App\Services\Mendeley\MendeleyClientInterface;
use App\Services\Mendeley\MendeleyOAuthClient;
use App\Services\Mendeley\MendeleyService;
use App\Services\Mendeley\ProcessMendeleyClient;
use App\Services\Telegram\HttpTelegramClient;
use App\Services\Telegram\ProcessTelegramClient;
use App\Services\Telegram\TelegramClientInterface;
use App\Services\Telegram\TelegramService;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AcademicSearchProvider::class.':openalex', OpenAlexSearchProvider::class);
        $this->app->bind(AcademicSearchProvider::class.':crossref', CrossrefSearchProvider::class);
        $this->app->bind(AcademicSearchProvider::class.':semantic_scholar', SemanticScholarSearchProvider::class);

        $this->app->singleton(AcademicSearchService::class, fn ($app) => new AcademicSearchService([
            $app->make(OpenAlexSearchProvider::class),
            $app->make(CrossrefSearchProvider::class),
            $app->make(SemanticScholarSearchProvider::class),
        ]));

        $this->app->singleton(MetadataValidator::class, fn ($app) => new MetadataValidator(
            $app->make(AcademicSearchService::class)
        ));

        // AI analysis (Fase 6): swappable LLM provider behind LlmClient.
        $this->app->singleton(LlmClient::class, OpenAiCompatibleLlmClient::class);
        $this->app->singleton(QualityChecker::class);
        $this->app->singleton(LiteratureAnalysisService::class, fn ($app) => new LiteratureAnalysisService(
            $app->make(LlmClient::class),
            $app->make(QualityChecker::class)
        ));
        $this->app->singleton(ResearchComparisonService::class, fn ($app) => new ResearchComparisonService(
            $app->make(LlmClient::class),
            $app->make(QualityChecker::class)
        ));

        // Keyword Researcher + legal full-text fetch (Fase 7).
        $this->app->singleton(KeywordResearchService::class, fn ($app) => new KeywordResearchService(
            $app->make(LlmClient::class)
        ));
        $this->app->singleton(PdfTextExtractor::class);
        $this->app->singleton(FullTextService::class, fn ($app) => new FullTextService(
            $app->make(AcademicApiClient::class),
            $app->make(PdfTextExtractor::class)
        ));

        // Mendeley integration (Fase 8 + Fase 10): swappable client
        // behind an interface so tests can fake the helper boundary.
        // Fase 10 adds a per-user factory: a user with their own
        // in-app OAuth tokens gets a direct HTTP client; everyone else
        // gets the vault helper (local) or the test fake.
        $this->app->singleton(MendeleyOAuthClient::class);
        $this->app->singleton(MendeleyClientFactory::class, fn ($app) => new MendeleyClientFactory(
            $app->make(MendeleyOAuthClient::class),
            fn () => $app->make(MendeleyClientInterface::class)
        ));
        $this->app->singleton(MendeleyClientInterface::class, fn () => new ProcessMendeleyClient(
            (string) config('mendeley.helper_path'),
            (int) config('mendeley.timeout', 30)
        ));
        $this->app->singleton(MendeleyService::class, fn ($app) => new MendeleyService(
            $app->make(MendeleyClientInterface::class),
            $app->make(MendeleyClientFactory::class),
            $app->make(FullTextService::class)
        ));

        // Telegram bot (Fase 9): swappable client behind an interface
        // so tests can fake the helper boundary. Env-direct mode
        // (TELEGRAM_BOT_TOKEN set, public deployment) calls the API
        // directly; otherwise the vault helper is used (local VM).
        $this->app->singleton(TelegramClientInterface::class, function () {
            $token = (string) config('telegram.bot_token', '');

            if ($token !== '') {
                return new HttpTelegramClient($token, (int) config('telegram.timeout', 30));
            }

            return new ProcessTelegramClient(
                (string) config('telegram.helper_path'),
                (int) config('telegram.timeout', 30)
            );
        });
        $this->app->singleton(TelegramService::class, fn ($app) => new TelegramService(
            $app->make(TelegramClientInterface::class),
            $app->make(LiteratureAnalysisService::class),
            $app->make(MendeleyService::class)
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);
    }
}
