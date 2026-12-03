<?php

namespace App\Http\Controllers;

use App\Models\ResearchProject;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ResearchProjectController extends Controller
{
    public function index(Request $request): Response
    {
        $projects = $request->user()->researchProjects()
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return Inertia::render('Projects/Index', [
            'projects' => $projects,
            'statuses' => ResearchProject::STATUSES,
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Projects/Create', [
            'statuses' => ResearchProject::STATUSES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules());
        $request->user()->researchProjects()->create($data);

        return to_route('projects.index')->with('success', 'Proyek riset berhasil dibuat.');
    }

    public function show(Request $request, int $project): Response
    {
        $owned = $this->ownedProject($request, $project);

        return Inertia::render('Projects/Show', [
            'project' => $owned,
            'latestKeywordSet' => $owned->keywordSets()->latest()->first()?->only([
                'id', 'status', 'keywords_id', 'keywords_en', 'error_message', 'updated_at',
            ]),
        ]);
    }

    public function edit(Request $request, int $project): Response
    {
        return Inertia::render('Projects/Edit', [
            'project' => $this->ownedProject($request, $project),
            'statuses' => ResearchProject::STATUSES,
        ]);
    }

    public function update(Request $request, int $project): RedirectResponse
    {
        $ownedProject = $this->ownedProject($request, $project);
        $ownedProject->update($request->validate($this->rules()));

        return to_route('projects.show', $ownedProject)->with('success', 'Proyek riset berhasil diperbarui.');
    }

    public function destroy(Request $request, int $project): RedirectResponse
    {
        $this->ownedProject($request, $project)->delete();

        return to_route('projects.index')->with('success', 'Proyek riset berhasil dihapus.');
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'status' => ['required', 'string', Rule::in(ResearchProject::STATUSES)],
        ];
    }

    private function ownedProject(Request $request, int $project): ResearchProject
    {
        return $request->user()->researchProjects()->findOrFail($project);
    }
}
