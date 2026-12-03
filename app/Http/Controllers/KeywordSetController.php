<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateKeywords;
use App\Models\KeywordSet;
use App\Models\ResearchProject;
use App\Services\AiAnalysis\KeywordResearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Keyword Researcher (Fase 7): generate ID + EN search-term variations
 * for one project, async via queue. The KeywordSet row's status is the
 * UI's source of truth (queued/running/done/failed). Re-generation
 * creates a new row — history is kept, the latest one is shown.
 */
class KeywordSetController extends Controller
{
    public function __construct(
        private readonly KeywordResearchService $service,
    ) {}

    /** Queue a new keyword generation (or return the running one). */
    public function store(Request $request, int $project): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);

        $running = $owned->keywordSets()->whereIn('status', ['queued', 'running'])->latest()->first();
        if ($running !== null) {
            return response()->json([
                'keyword_set_id' => $running->id,
                'status' => $running->status,
                'already_running' => true,
            ], 200);
        }

        $set = KeywordSet::create([
            'project_id' => $owned->id,
            'status' => 'queued',
        ]);

        GenerateKeywords::dispatch($set->id);

        return response()->json([
            'keyword_set_id' => $set->id,
            'status' => 'queued',
        ], 201);
    }

    /** Pollable status for the keyword panel. */
    public function status(Request $request, int $project, int $keywordSet): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);
        $record = $owned->keywordSets()->findOrFail($keywordSet);

        return response()->json([
            'keyword_set_id' => $record->id,
            'status' => $record->status,
            'keywords_id' => $record->keywordsId(),
            'keywords_en' => $record->keywordsEn(),
            'error_message' => $record->error_message,
        ]);
    }

    private function ownedProject(Request $request, int $project): ResearchProject
    {
        return $request->user()->researchProjects()->findOrFail($project);
    }
}
