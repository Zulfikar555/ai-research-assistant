<?php

namespace App\Http\Controllers;

use App\Models\Paper;
use App\Models\ResearchProject;
use App\Services\AcademicSearch\AcademicSearchService;
use App\Services\AcademicSearch\Exceptions\ProviderRateLimitedException;
use App\Services\AcademicSearch\Exceptions\ProviderUnavailableException;
use App\Services\AiAnalysis\FullTextService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Journal PDF download (Fase 10, SPEC "DOWNLOAD PDF").
 *
 * The PDF is downloaded ONLY from a legal open-access location, via
 * FullTextService::download() (provider pdf_url first, then a lazy
 * Unpaywall lookup — OA only, never paywall or piracy). The file is
 * streamed straight to the user as an attachment from a temp file
 * (deleted after send); no copy is ever stored on the server, per
 * SPEC ("Jangan menyimpan salinan dokumen yang tidak diizinkan").
 *
 * When no legal OA PDF exists the user gets an honest error instead
 * of a broken file: the PDF status badges (available / limited /
 * unavailable) already say so on the cards, and a failed download
 * redirects back with the reason.
 */
class JournalDownloadController extends Controller
{
    public function __construct(
        private readonly FullTextService $fullText,
        private readonly AcademicSearchService $search,
    ) {}

    /** Download the OA PDF of a saved paper (workspace detail page). */
    public function downloadSaved(Request $request, int $project, int $savedPaper): BinaryFileResponse|RedirectResponse
    {
        $owned = $this->ownedProject($request, $project);
        $saved = $owned->savedPapers()->findOrFail($savedPaper);

        return $this->downloadFor($request, $saved->paper);
    }

    /**
     * Download the OA PDF of a search result (article detail / result
     * card). The article is re-fetched live from its provider — the
     * client never supplies the metadata — exactly like saving it.
     */
    public function downloadArticle(Request $request, int $project): BinaryFileResponse|RedirectResponse
    {
        $owned = $this->ownedProject($request, $project);

        $data = $request->validate([
            'provider' => ['required', 'string', 'in:'.implode(',', AcademicSearchService::providerKeys())],
            'id' => ['required', 'string', 'max:300'],
        ]);

        try {
            $normalized = $this->search->article($data['provider'], (string) $data['id']);
        } catch (ProviderRateLimitedException $exception) {
            return $this->failure($request, $exception->getMessage(), 429);
        } catch (ProviderUnavailableException $exception) {
            if ($exception->status === 404) {
                return $this->failure($request, 'Artikel tidak ditemukan pada sumber aslinya.', 404);
            }

            report($exception);

            return $this->failure($request, 'Gagal mengambil artikel dari penyedia.', 502);
        } catch (\Throwable $exception) {
            report($exception);

            return $this->failure($request, 'Gagal mengambil artikel dari penyedia.', 502);
        }

        if ($normalized === null) {
            return $this->failure($request, 'Artikel tidak ditemukan pada sumber aslinya.', 404);
        }

        return $this->downloadFor($request, Paper::findOrCreateFromNormalized($normalized));
    }

    private function downloadFor(Request $request, Paper $paper): BinaryFileResponse|RedirectResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'journal-dl-');

        if ($path === false) {
            return $this->failure($request, 'Tidak dapat menyiapkan unduhan di server.', 500);
        }

        try {
            $result = $this->fullText->download($paper, $path);
        } catch (ProviderRateLimitedException $exception) {
            @unlink($path);

            return $this->failure($request, $exception->getMessage(), 429);
        }

        if (isset($result['error'])) {
            @unlink($path);

            return $this->failure($request, $result['error'], ! empty($result['unavailable']) ? 404 : 502);
        }

        $filename = $this->filenameFor($paper);

        return response()
            ->download($path, $filename, ['Content-Type' => 'application/pdf'])
            ->deleteFileAfterSend(true);
    }

    private function filenameFor(Paper $paper): string
    {
        $slug = Str::slug(Str::limit((string) $paper->title, 60, ''));

        return ($slug !== '' ? $slug : 'paper-'.$paper->id).'.pdf';
    }

    private function failure(Request $request, string $message, int $status): RedirectResponse
    {
        if ($request->expectsJson()) {
            abort($status, $message);
        }

        return redirect()->back()->with('error', $message);
    }

    private function ownedProject(Request $request, int $project): ResearchProject
    {
        return $request->user()->researchProjects()->findOrFail($project);
    }
}
