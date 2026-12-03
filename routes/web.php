<?php

use App\Http\Controllers\ExportController;
use App\Http\Controllers\FullTextController;
use App\Http\Controllers\JournalDownloadController;
use App\Http\Controllers\KeywordSetController;
use App\Http\Controllers\MendeleyController;
use App\Http\Controllers\MendeleyOAuthController;
use App\Http\Controllers\PaperAnalysisController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectJournalSearchController;
use App\Http\Controllers\ResearchComparisonController;
use App\Http\Controllers\ResearchProjectController;
use App\Http\Controllers\SavedPaperController;
use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Landing');
})->name('home');

Route::get('/dashboard', function (Request $request) {
    return Inertia::render('Dashboard', [
        'mendeley' => app(\App\Services\Mendeley\MendeleyService::class)
            ->statusSummary($request->user()),
        'telegram' => app(\App\Services\Telegram\TelegramService::class)
            ->statusSummary($request->user()),
    ]);
})->middleware(['auth', 'verified'])->name('dashboard');

// Telegram webhook (Fase 9): public deployment only. This VM has no
// public ports, so the webhook is never registered here — polling is
// the working path. Secret header checked by the controller.
Route::post('/telegram/webhook', [TelegramWebhookController::class, 'store'])
    ->middleware('throttle:60,1')
    ->name('telegram.webhook');

Route::middleware('auth')->group(function () {
    Route::get('/projects/{project}/search', [ProjectJournalSearchController::class, 'index'])->name('projects.search');
    Route::post('/projects/{project}/search', [ProjectJournalSearchController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('projects.search.store');
    Route::get('/projects/{project}/search/{searchId}/status', [ProjectJournalSearchController::class, 'status'])
        ->name('projects.search.status');
    Route::get('/projects/{project}/articles', [ProjectJournalSearchController::class, 'article'])
        ->name('projects.articles.show');
    Route::get('/projects/{project}/articles/validate', [ProjectJournalSearchController::class, 'validate'])
        ->name('projects.articles.validate');

    // Saved-papers workspace (Fase 4): list / save / detail / notes / remove.
    Route::get('/projects/{project}/papers', [SavedPaperController::class, 'index'])->name('projects.papers.index');
    Route::post('/projects/{project}/papers', [SavedPaperController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('projects.papers.store');
    Route::get('/projects/{project}/papers/{savedPaper}', [SavedPaperController::class, 'show'])->name('projects.papers.show');
    Route::patch('/projects/{project}/papers/{savedPaper}', [SavedPaperController::class, 'update'])->name('projects.papers.update');
    Route::delete('/projects/{project}/papers/{savedPaper}', [SavedPaperController::class, 'destroy'])->name('projects.papers.destroy');

    // Export RIS/BibTeX (Fase 5): whole project or one saved paper.
    Route::get('/projects/{project}/exports/{format}', [ExportController::class, 'downloadAll'])
        ->where('format', 'ris|bibtex')
        ->middleware('throttle:20,1')
        ->name('projects.exports.download');
    Route::get('/projects/{project}/papers/{savedPaper}/exports/{format}', [ExportController::class, 'downloadOne'])
        ->where('format', 'ris|bibtex')
        ->middleware('throttle:20,1')
        ->name('projects.papers.exports.download');

    // AI literature analysis (Fase 6): per saved paper, async via queue.
    Route::post('/projects/{project}/papers/{savedPaper}/analyses', [PaperAnalysisController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('projects.papers.analyses.store');
    Route::get('/projects/{project}/papers/{savedPaper}/analyses/{analysis}', [PaperAnalysisController::class, 'show'])
        ->name('projects.papers.analyses.show');
    Route::get('/projects/{project}/papers/{savedPaper}/analyses/{analysis}/status', [PaperAnalysisController::class, 'status'])
        ->name('projects.papers.analyses.status');

    // Literature comparison + gap candidates (Fase 6).
    Route::get('/projects/{project}/comparisons', [ResearchComparisonController::class, 'index'])
        ->name('projects.comparisons.index');
    Route::post('/projects/{project}/comparisons', [ResearchComparisonController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('projects.comparisons.store');
    Route::get('/projects/{project}/comparisons/{comparison}', [ResearchComparisonController::class, 'show'])
        ->name('projects.comparisons.show');
    Route::get('/projects/{project}/comparisons/{comparison}/status', [ResearchComparisonController::class, 'status'])
        ->name('projects.comparisons.status');

    // Keyword Researcher (Fase 7): ID + EN keyword variations, async.
    Route::post('/projects/{project}/keywords', [KeywordSetController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('projects.keywords.store');
    Route::get('/projects/{project}/keywords/{keywordSet}/status', [KeywordSetController::class, 'status'])
        ->name('projects.keywords.status');

    // Legal open-access full text (Fase 7): fetch + extract, async.
    Route::post('/projects/{project}/papers/{savedPaper}/full-text', [FullTextController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('projects.papers.fulltext.store');
    Route::get('/projects/{project}/papers/{savedPaper}/full-text/status', [FullTextController::class, 'status'])
        ->name('projects.papers.fulltext.status');

    // Journal PDF download (Fase 10, SPEC "DOWNLOAD PDF"): OA only,
    // streamed as an attachment from a temp file, never stored.
    Route::get('/projects/{project}/papers/{savedPaper}/download', [JournalDownloadController::class, 'downloadSaved'])
        ->middleware('throttle:10,1')
        ->name('projects.papers.download');
    Route::get('/projects/{project}/articles/download', [JournalDownloadController::class, 'downloadArticle'])
        ->middleware('throttle:10,1')
        ->name('projects.articles.download');

    // Mendeley integration (Fase 8): vault credential, sync via queue.
    // Fase 10 adds per-user in-app OAuth (GET connect/callback) and
    // the auto-sync toggle, so the hosted deployment can serve every
    // user with their own Mendeley account.
    Route::get('/mendeley/connect', [MendeleyOAuthController::class, 'connect'])
        ->name('mendeley.connect');
    Route::get('/mendeley/callback', [MendeleyOAuthController::class, 'callback'])
        ->name('mendeley.callback');
    Route::post('/mendeley/auto-sync', [MendeleyController::class, 'autoSync'])
        ->middleware('throttle:10,1')
        ->name('mendeley.auto-sync');
    Route::get('/mendeley/status', [MendeleyController::class, 'status'])
        ->name('mendeley.status');
    Route::post('/mendeley/reconnect', [MendeleyController::class, 'reconnect'])
        ->middleware('throttle:10,1')
        ->name('mendeley.reconnect');
    Route::post('/mendeley/disconnect', [MendeleyController::class, 'disconnect'])
        ->middleware('throttle:10,1')
        ->name('mendeley.disconnect');
    Route::post('/projects/{project}/papers/{savedPaper}/mendeley', [MendeleyController::class, 'save'])
        ->middleware('throttle:10,1')
        ->name('projects.papers.mendeley.store');
    Route::get('/projects/{project}/papers/{savedPaper}/mendeley/status', [MendeleyController::class, 'saveStatus'])
        ->name('projects.papers.mendeley.status');
    Route::post('/projects/{project}/mendeley/import', [MendeleyController::class, 'import'])
        ->middleware('throttle:10,1')
        ->name('projects.mendeley.import.store');
    Route::get('/projects/{project}/mendeley/import/status', [MendeleyController::class, 'importStatus'])
        ->name('projects.mendeley.import.status');

    Route::resource('projects', ResearchProjectController::class);

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
