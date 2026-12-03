<?php

namespace App\Http\Controllers;

use App\Jobs\BuildResearchComparison;
use App\Models\ResearchComparison;
use App\Models\ResearchProject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Literature comparison + research-gap candidates (Fase 6).
 * The comparison table is built from the papers' existing AI analyses;
 * the LLM only writes the synthesis summary and gap candidates. A
 * comparison needs 2–8 saved papers, each with a finished analysis.
 */
class ResearchComparisonController extends Controller
{
    /** List of comparisons + papers eligible for a new comparison. */
    public function index(Request $request, int $project): Response
    {
        $owned = $this->ownedProject($request, $project);

        $comparisons = $owned->comparisons()->latest()->paginate(10)->withQueryString();

        $savedPapers = $owned->savedPapers()
            ->with(['paper', 'latestAnalysis'])
            ->latest()
            ->get()
            ->map(fn ($saved) => [
                'id' => $saved->id,
                'title' => $saved->paper->title,
                'authors' => $saved->paper->authors ?? [],
                'year' => $saved->paper->year,
                'has_analysis' => $saved->latestAnalysis !== null && $saved->latestAnalysis->status === 'done',
                'analysis_status' => $saved->latestAnalysis?->status,
            ]);

        return Inertia::render('Projects/Comparisons/Index', [
            'project' => $owned->only(['id', 'title', 'status']),
            'comparisons' => $comparisons,
            'savedPapers' => $savedPapers,
        ]);
    }

    /** Create a comparison of 2–8 analysed papers and queue the build. */
    public function store(Request $request, int $project): RedirectResponse
    {
        $owned = $this->ownedProject($request, $project);

        $min = max(2, (int) config('ai.comparison.min_papers', 2));
        $max = max($min, (int) config('ai.comparison.max_papers', 8));

        $data = $request->validate([
            'saved_paper_ids' => ['required', 'array', 'min:'.$min, 'max:'.$max],
            'saved_paper_ids.*' => [
                'integer',
                Rule::exists('saved_papers', 'id')->where('project_id', $owned->id),
            ],
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['saved_paper_ids'])));

        if (count($ids) < $min) {
            return redirect()->back()->withErrors([
                'saved_paper_ids' => "Pilih minimal {$min} paper yang berbeda.",
            ]);
        }

        $analysed = $owned->savedPapers()
            ->whereIn('id', $ids)
            ->whereHas('latestAnalysis', fn ($query) => $query->where('status', 'done'))
            ->pluck('id')
            ->all();

        $missing = array_values(array_diff($ids, array_map('intval', $analysed)));
        if ($missing !== []) {
            return redirect()->back()->withErrors([
                'saved_paper_ids' => 'Semua paper yang dibandingkan harus sudah punya analisis AI yang selesai. Analisis dulu paper yang belum dianalisis.',
            ]);
        }

        $comparison = ResearchComparison::create([
            'project_id' => $owned->id,
            'saved_paper_ids' => $ids,
            'status' => 'queued',
        ]);

        BuildResearchComparison::dispatch($comparison->id);

        return redirect()
            ->route('projects.comparisons.show', ['project' => $owned->id, 'comparison' => $comparison->id])
            ->with('success', 'Perbandingan dibuat dan sedang diproses.');
    }

    /** Comparison result: table + summary + gap candidates. */
    public function show(Request $request, int $project, int $comparison): Response
    {
        $owned = $this->ownedProject($request, $project);
        $record = $owned->comparisons()->findOrFail($comparison);

        return Inertia::render('Projects/Comparisons/Show', [
            'project' => $owned->only(['id', 'title', 'status']),
            'comparison' => $record,
        ]);
    }

    /** Pollable status for the comparison page. */
    public function status(Request $request, int $project, int $comparison): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);
        $record = $owned->comparisons()->findOrFail($comparison);

        return response()->json([
            'comparison_id' => $record->id,
            'status' => $record->status,
            'quality_status' => $record->quality_status,
            'error_message' => $record->error_message,
        ]);
    }

    private function ownedProject(Request $request, int $project): ResearchProject
    {
        return $request->user()->researchProjects()->findOrFail($project);
    }
}
