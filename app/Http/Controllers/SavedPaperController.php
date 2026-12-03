<?php

namespace App\Http\Controllers;

use App\Jobs\SaveToMendeley;
use App\Models\MendeleySyncLog;
use App\Models\Paper;
use App\Models\PaperFullText;
use App\Models\ResearchProject;
use App\Services\AcademicSearch\AcademicSearchService;
use App\Services\AcademicSearch\Exceptions\ProviderRateLimitedException;
use App\Services\AcademicSearch\Exceptions\ProviderUnavailableException;
use App\Services\AcademicSearch\MetadataValidator;
use App\Services\Mendeley\MendeleyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SavedPaperController extends Controller
{
    public function __construct(
        private readonly AcademicSearchService $search,
        private readonly MetadataValidator $validator,
        private readonly MendeleyService $mendeley,
    ) {}

    /** Saved-papers workspace for one project, newest first. */
    public function index(Request $request, int $project): Response
    {
        $owned = $this->ownedProject($request, $project);

        $saved = $owned->savedPapers()
            ->with('paper')
            ->latest()
            ->paginate(15)
            ->withQueryString();

        $exportHistories = $owned->exportHistories()
            ->latest('exported_at')
            ->latest('id')
            ->take(10)
            ->get(['id', 'format', 'paper_count', 'exported_at']);

        $lastImport = MendeleySyncLog::where('user_id', $request->user()->id)
            ->where('direction', 'import')
            ->where('project_id', $owned->id)
            ->latest('id')
            ->first();

        return Inertia::render('Projects/SavedPapers/Index', [
            'project' => $owned->only(['id', 'title', 'status']),
            'savedPapers' => $saved,
            'exportHistories' => $exportHistories,
            'mendeley' => [
                'connected' => $this->mendeley->isConnected($request->user()),
                'lastImport' => $lastImport?->only([
                    'id', 'status', 'imported_count', 'skipped_count', 'failed_count', 'message', 'created_at',
                ]),
            ],
        ]);
    }

    /**
     * Save a search result into the workspace. The paper is re-fetched live
     * from its provider and only real provider metadata is stored — the
     * client never supplies the metadata itself, so nothing can be invented.
     */
    public function store(Request $request, int $project): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);

        $data = $request->validate([
            'provider' => ['required', 'string', 'in:'.implode(',', AcademicSearchService::providerKeys())],
            'provider_id' => ['required', 'string', 'max:300'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $paper = $this->search->article($data['provider'], (string) $data['provider_id']);
        } catch (ProviderRateLimitedException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'rate_limited' => true,
            ], 429);
        } catch (ProviderUnavailableException $exception) {
            if ($exception->status === 404) {
                return response()->json(['message' => 'Artikel tidak ditemukan pada sumber aslinya.'], 404);
            }

            report($exception);

            return response()->json(['message' => 'Gagal mengambil artikel dari penyedia.'], 502);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Gagal mengambil artikel dari penyedia.'], 502);
        }

        if ($paper === null) {
            return response()->json(['message' => 'Artikel tidak ditemukan pada sumber aslinya.'], 404);
        }

        $model = Paper::findOrCreateFromNormalized($paper);

        $saved = $owned->savedPapers()->firstOrCreate(
            ['paper_id' => $model->id],
            ['notes' => $data['notes'] ?? null]
        );

        // Auto-sync (Fase 10): a newly saved paper is pushed to the
        // owner's Mendeley automatically when they are connected and
        // have not switched auto-sync off. The job logs failures
        // honestly; a Mendeley failure never fails the save itself.
        if ($saved->wasRecentlyCreated && $this->mendeley->autoSyncEnabled($request->user())) {
            $this->mendeley->startSyncLog($request->user(), $owned->id, $saved->id, 'export');
            SaveToMendeley::dispatch($saved->id);
        }

        return response()->json([
            'saved_paper_id' => $saved->id,
            'paper_id' => $model->id,
            'already_saved' => ! $saved->wasRecentlyCreated,
            'paper' => $model->only(['id', 'doi', 'title', 'authors', 'year', 'publisher', 'source', 'pdf_status', 'open_access']),
        ], $saved->wasRecentlyCreated ? 201 : 200);
    }

    /** Saved-paper detail, with a fresh metadata validation of the stored record. */
    public function show(Request $request, int $project, int $savedPaper): Response
    {
        $owned = $this->ownedProject($request, $project);
        $saved = $owned->savedPapers()->with('paper')->findOrFail($savedPaper);

        $validation = $this->validator->validate($saved->paper->toNormalizedArray());

        $fullText = PaperFullText::where('paper_id', $saved->paper_id)->first();

        return Inertia::render('Projects/SavedPapers/Show', [
            'project' => $owned->only(['id', 'title', 'status']),
            'savedPaper' => $saved,
            'paper' => $saved->paper,
            'validation' => $validation,
            'fullText' => $fullText?->only(['id', 'status', 'source', 'text_chars', 'error_message', 'updated_at']),
            'latestAnalysis' => $saved->latestAnalysis()->first()?->only([
                'id', 'status', 'input_scope', 'quality_status', 'relevance_score', 'error_message', 'updated_at',
            ]),
            'mendeley' => [
                'document_id' => $saved->mendeley_document_id,
                'connected' => $this->mendeley->isConnected($request->user()),
                'pdf_status' => $saved->pdf_status,
                'mendeley_file_id' => $saved->mendeley_file_id,
            ],
        ]);
    }

    /** Edit the note attached to a saved paper. */
    public function update(Request $request, int $project, int $savedPaper): RedirectResponse
    {
        $owned = $this->ownedProject($request, $project);
        $saved = $owned->savedPapers()->findOrFail($savedPaper);

        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $saved->update(['notes' => $data['notes'] ?? null]);

        return redirect()->back()->with('success', 'Catatan disimpan.');
    }

    /** Remove a paper from this project. The Paper row itself stays (it may be saved elsewhere). */
    public function destroy(Request $request, int $project, int $savedPaper): RedirectResponse
    {
        $owned = $this->ownedProject($request, $project);
        $saved = $owned->savedPapers()->findOrFail($savedPaper);
        $saved->delete();

        return redirect()->back()->with('success', 'Artikel dihapus dari workspace.');
    }

    private function ownedProject(Request $request, int $project): ResearchProject
    {
        return $request->user()->researchProjects()->findOrFail($project);
    }
}
