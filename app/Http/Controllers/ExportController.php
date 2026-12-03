<?php

namespace App\Http\Controllers;

use App\Models\ExportHistory;
use App\Models\ResearchProject;
use App\Services\AcademicSearch\ExportService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class ExportController extends Controller
{
    public function __construct(
        private readonly ExportService $exports,
    ) {}

    /**
     * Download every saved paper of a project as one RIS or BibTeX file.
     * Only the project's own stored metadata is exported. An empty project
     * still returns a valid (empty) file and is recorded in the history.
     */
    public function downloadAll(Request $request, int $project, string $format): Response
    {
        $owned = $this->ownedProject($request, $project);
        $format = $this->validatedFormat($format);

        $saved = $owned->savedPapers()->with('paper')->orderBy('id')->get();
        $papers = $saved->map(fn ($row) => $row->paper);

        $content = $this->generate($format, $papers);
        $this->record($owned, $format, $papers->count());

        $slug = Str::slug($owned->title) ?: 'project-'.$owned->id;

        return $this->download($content, $format, "project-{$slug}-references.".ExportService::EXTENSIONS[$format]);
    }

    /** Download one saved paper as a single-record RIS or BibTeX file. */
    public function downloadOne(Request $request, int $project, int $savedPaper, string $format): Response
    {
        $owned = $this->ownedProject($request, $project);
        $format = $this->validatedFormat($format);

        $saved = $owned->savedPapers()->with('paper')->findOrFail($savedPaper);
        $paper = $saved->paper;

        $content = $this->generate($format, [$paper]);
        $this->record($owned, $format, 1);

        $slug = Str::slug($paper->title);
        $slug = $slug !== '' ? substr($slug, 0, 50) : 'paper-'.$paper->id;

        return $this->download($content, $format, $slug.'.'.ExportService::EXTENSIONS[$format]);
    }

    /** @param  iterable<\App\Models\Paper>  $papers */
    private function generate(string $format, iterable $papers): string
    {
        return $format === 'ris'
            ? $this->exports->toRis($papers)
            : $this->exports->toBibtex($papers);
    }

    private function record(ResearchProject $project, string $format, int $count): void
    {
        ExportHistory::create([
            'project_id' => $project->id,
            'format' => $format,
            'paper_count' => $count,
            'exported_at' => now(),
        ]);
    }

    private function download(string $content, string $format, string $filename): Response
    {
        return response($content, 200, [
            'Content-Type' => ExportService::CONTENT_TYPES[$format],
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function validatedFormat(string $format): string
    {
        if (! in_array($format, ExportService::FORMATS, true)) {
            abort(404);
        }

        return $format;
    }

    private function ownedProject(Request $request, int $project): ResearchProject
    {
        return $request->user()->researchProjects()->findOrFail($project);
    }
}
