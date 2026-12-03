<?php

namespace App\Http\Controllers;

use App\Jobs\AnalyzeSavedPaper;
use App\Models\PaperAnalysis;
use App\Models\PaperFullText;
use App\Models\ResearchProject;
use App\Services\AiAnalysis\LiteratureAnalysisService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AI literature analysis for one saved paper (Fase 6).
 * Analysis runs async on the queue; the row's status is the UI's source
 * of truth (queued/running/done/failed). Re-analysis creates a new row —
 * history is kept, the latest one is shown.
 */
class PaperAnalysisController extends Controller
{
    public function __construct(
        private readonly LiteratureAnalysisService $service,
    ) {}

    /** Queue a new analysis (or return the running one). */
    public function store(Request $request, int $project, int $savedPaper): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);
        $saved = $owned->savedPapers()->with('paper')->findOrFail($savedPaper);

        $data = $request->validate([
            'full_text' => ['sometimes', 'boolean'],
        ]);
        $useFullText = (bool) ($data['full_text'] ?? false);

        $running = $saved->analyses()->whereIn('status', ['queued', 'running'])->latest()->first();
        if ($running !== null) {
            return response()->json([
                'analysis_id' => $running->id,
                'status' => $running->status,
                'already_running' => true,
            ], 200);
        }

        if ($useFullText) {
            // Full-text analysis needs a ready extracted full text. Fail
            // honestly instead of silently falling back to abstract scope
            // and mislabelling the result.
            $fullText = PaperFullText::where('paper_id', $saved->paper_id)
                ->where('status', 'ready')
                ->first();

            if ($fullText === null || ! $fullText->isReady()) {
                return response()->json([
                    'message' => 'Full text belum tersedia untuk paper ini. Ambil dulu dari sumber open access.',
                    'full_text_available' => false,
                ], 422);
            }

            $analysis = PaperAnalysis::create([
                'saved_paper_id' => $saved->id,
                'input_scope' => 'full_text',
                'status' => 'queued',
            ]);

            AnalyzeSavedPaper::dispatch($analysis->id, true);

            return response()->json([
                'analysis_id' => $analysis->id,
                'status' => 'queued',
                'input_scope' => 'full_text',
            ], 201);
        }

        $analysis = PaperAnalysis::create([
            'saved_paper_id' => $saved->id,
            'input_scope' => $this->service->inputScope($saved->paper),
            'status' => 'queued',
        ]);

        AnalyzeSavedPaper::dispatch($analysis->id);

        return response()->json([
            'analysis_id' => $analysis->id,
            'status' => 'queued',
        ], 201);
    }

    /** Analysis result, with its evidence rows and the analysed paper. */
    public function show(Request $request, int $project, int $savedPaper, int $analysis): Response
    {
        $owned = $this->ownedProject($request, $project);
        $saved = $owned->savedPapers()->with('paper')->findOrFail($savedPaper);
        $record = $saved->analyses()->with('evidences')->findOrFail($analysis);

        return Inertia::render('Projects/Analyses/Show', [
            'project' => $owned->only(['id', 'title', 'status']),
            'savedPaper' => $saved->only(['id', 'notes']),
            'paper' => $saved->paper,
            'analysis' => $record,
            'evidences' => $record->evidences,
        ]);
    }

    /** Pollable status for the analysis panel. */
    public function status(Request $request, int $project, int $savedPaper, int $analysis): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);
        $saved = $owned->savedPapers()->findOrFail($savedPaper);
        $record = $saved->analyses()->findOrFail($analysis);

        return response()->json([
            'analysis_id' => $record->id,
            'status' => $record->status,
            'input_scope' => $record->input_scope,
            'quality_status' => $record->quality_status,
            'relevance_score' => $record->relevance_score,
            'error_message' => $record->error_message,
        ]);
    }

    private function ownedProject(Request $request, int $project): ResearchProject
    {
        return $request->user()->researchProjects()->findOrFail($project);
    }
}
