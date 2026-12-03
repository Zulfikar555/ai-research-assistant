<?php

namespace App\Http\Controllers;

use App\Jobs\FetchFullText;
use App\Models\PaperFullText;
use App\Models\ResearchProject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Legal open-access full-text fetch (Fase 7): download + extract the
 * PDF of one saved paper, async via queue. The PaperFullText row's
 * status is the UI's source of truth (pending/running/ready/failed/
 * unavailable). A paper has at most one full-text row; re-fetching a
 * failed/unavailable row resets it, a ready row is returned as-is.
 */
class FullTextController extends Controller
{
    /** Queue a full-text fetch (or return the current state). */
    public function store(Request $request, int $project, int $savedPaper): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);
        $saved = $owned->savedPapers()->findOrFail($savedPaper);

        $record = PaperFullText::firstOrCreate(
            ['paper_id' => $saved->paper_id],
            ['status' => 'pending']
        );

        // A row that was already pending/running belongs to an in-flight
        // fetch — return it instead of queueing a duplicate. A row created
        // just now (wasRecentlyCreated) still needs its first dispatch.
        if (! $record->wasRecentlyCreated && in_array($record->status, ['pending', 'running'], true)) {
            return response()->json([
                'full_text_id' => $record->id,
                'status' => $record->status,
                'already_running' => true,
            ], 200);
        }

        if ($record->status === 'ready') {
            return response()->json([
                'full_text_id' => $record->id,
                'status' => 'ready',
                'text_chars' => $record->text_chars,
                'source' => $record->source,
                'already_ready' => true,
            ], 200);
        }

        // failed / unavailable: try again from scratch.
        $record->update([
            'status' => 'pending',
            'source' => null,
            'source_url' => null,
            'text' => null,
            'text_chars' => 0,
            'error_message' => null,
        ]);

        FetchFullText::dispatch($record->id);

        return response()->json([
            'full_text_id' => $record->id,
            'status' => 'pending',
        ], 201);
    }

    /** Pollable status for the full-text panel. */
    public function status(Request $request, int $project, int $savedPaper): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);
        $saved = $owned->savedPapers()->findOrFail($savedPaper);
        $record = PaperFullText::where('paper_id', $saved->paper_id)->first();

        if ($record === null) {
            return response()->json(['status' => 'none']);
        }

        return response()->json([
            'full_text_id' => $record->id,
            'status' => $record->status,
            'source' => $record->source,
            'text_chars' => $record->text_chars,
            'error_message' => $record->error_message,
        ]);
    }

    private function ownedProject(Request $request, int $project): ResearchProject
    {
        return $request->user()->researchProjects()->findOrFail($project);
    }
}
