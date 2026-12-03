<?php

namespace App\Http\Controllers;

use App\Http\Requests\JournalSearchRequest;
use App\Jobs\SearchAcademicPapers;
use App\Models\ResearchProject;
use App\Services\AcademicSearch\AcademicSearchService;
use App\Services\AcademicSearch\Exceptions\ProviderRateLimitedException;
use App\Services\AcademicSearch\Exceptions\ProviderUnavailableException;
use App\Services\AcademicSearch\MetadataValidator;
use App\Services\AcademicSearch\PaperNormalizer;
use App\Services\AcademicSearch\SearchRunStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ProjectJournalSearchController extends Controller
{
    public function __construct(
        private readonly SearchRunStore $runs,
        private readonly AcademicSearchService $search,
        private readonly MetadataValidator $validator,
    ) {}

    /** Search page: form, filters and (when present) the results of a run. */
    public function index(Request $request, int $project): Response
    {
        $owned = $this->ownedProject($request, $project);
        $searchId = (string) $request->query('search_id', '');
        $run = null;

        if ($searchId !== '' && $this->isUuid($searchId)) {
            $run = $this->runs->get($owned->id, $searchId);
        }

        // Keys of papers already saved in this project, so the UI can mark
        // them as saved without another round trip.
        $savedPapers = $owned->papers()->get(['doi', 'title_key']);
        $savedKeys = [
            'dois' => $savedPapers->pluck('doi')->filter()->values()->all(),
            'titleKeys' => $savedPapers->pluck('title_key')->filter()->values()->all(),
        ];

        return Inertia::render('Projects/Search', [
            'project' => $owned->only(['id', 'title', 'status']),
            'providers' => AcademicSearchService::providerOptions(),
            'searchId' => $run !== null ? $searchId : null,
            'search' => $run,
            'savedKeys' => $savedKeys,
            // Latest generated keyword set (if any) for one-click prefill.
            'keywordSet' => $owned->keywordSets()->latest()->first()?->only([
                'id', 'status', 'keywords_id', 'keywords_en', 'updated_at',
            ]),
            // Prefill the query box from ?q= (e.g. a keyword chip link).
            'initialQuery' => (string) $request->query('q', ''),
        ]);
    }

    /** Queue a search; results arrive through the polling endpoint. */
    public function store(JournalSearchRequest $request, int $project): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);
        $criteria = $request->criteria();

        $searchId = (string) Str::uuid();
        $this->runs->start($owned->id, $searchId, $criteria);

        SearchAcademicPapers::dispatch($owned->id, $searchId, $criteria);

        return response()->json([
            'search_id' => $searchId,
            'status' => SearchRunStore::STATUS_QUEUED,
            'results_url' => route('projects.search', ['project' => $owned->id, 'search_id' => $searchId]),
            'status_url' => route('projects.search.status', ['project' => $owned->id, 'searchId' => $searchId]),
        ], 202);
    }

    /** Poll a queued/running/completed search run. */
    public function status(Request $request, int $project, string $searchId): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);
        abort_unless($this->isUuid($searchId), 404);

        $run = $this->runs->get($owned->id, $searchId);
        abort_if($run === null, 404);

        return response()->json($run);
    }

    /**
     * Article detail. Metadata is requested live from the source API and never
     * invented: when the provider cannot serve the record, the page says so.
     */
    public function article(Request $request, int $project): Response
    {
        $owned = $this->ownedProject($request, $project);

        $data = $request->validate([
            'provider' => ['required', 'string', 'in:'.implode(',', AcademicSearchService::providerKeys())],
            'id' => ['required', 'string', 'max:300'],
        ]);

        $paper = null;
        $error = null;

        try {
            $paper = $this->search->article($data['provider'], (string) $data['id']);
            if ($paper === null) {
                $error = 'Artikel tidak ditemukan pada sumber aslinya.';
            }
        } catch (\App\Services\AcademicSearch\Exceptions\ProviderRateLimitedException $exception) {
            $error = $exception->getMessage();
        } catch (\Throwable $exception) {
            report($exception);
            $error = 'Gagal mengambil detail artikel dari penyedia: '.$exception->getMessage();
        }

        return Inertia::render('Projects/Article', [
            'project' => $owned->only(['id', 'title']),
            'provider' => $data['provider'],
            'providerId' => (string) $data['id'],
            'paper' => $paper,
            'error' => $error,
            'savedPaperId' => $paper !== null ? $this->savedPaperId($owned, $paper) : null,
        ]);
    }

    /**
     * Validate one article's metadata against the authoritative record.
     * The article itself is re-fetched live first, so the validated metadata
     * is always real provider data. Rate limits come back as a 200 with the
     * rate_limited flag, so the UI can say so instead of failing the page.
     */
    public function validate(Request $request, int $project): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);

        $data = $request->validate([
            'provider' => ['required', 'string', 'in:'.implode(',', AcademicSearchService::providerKeys())],
            'id' => ['required', 'string', 'max:300'],
        ]);

        try {
            $paper = $this->search->article($data['provider'], (string) $data['id']);
        } catch (ProviderRateLimitedException $exception) {
            return response()->json([
                'paper' => null,
                'validation' => [
                    'status' => 'unverified',
                    'source' => null,
                    'rate_limited' => true,
                    'error' => $exception->getMessage(),
                    'checked_at' => now()->toIso8601String(),
                    'fields' => [],
                    'cached' => false,
                ],
            ]);
        } catch (ProviderUnavailableException $exception) {
            if ($exception->status === 404) {
                return response()->json(['message' => 'Artikel tidak ditemukan pada sumber aslinya.'], 404);
            }

            report($exception);

            return response()->json(['message' => 'Gagal mengambil detail artikel dari penyedia.'], 502);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Gagal mengambil detail artikel dari penyedia.'], 502);
        }

        if ($paper === null) {
            return response()->json(['message' => 'Artikel tidak ditemukan pada sumber aslinya.'], 404);
        }

        return response()->json([
            'paper' => $paper,
            'validation' => $this->validator->validate($paper),
            'saved_paper_id' => $this->savedPaperId($owned, $paper),
        ]);
    }

    /** Id of the saved-paper row for this paper in this project, or null. */
    private function savedPaperId(ResearchProject $project, array $paper): ?int
    {
        $doi = PaperNormalizer::doi($paper['doi'] ?? null);
        $titleKey = PaperNormalizer::titleKey($paper['title'] ?? null);

        $saved = $project->savedPapers()
            ->whereHas('paper', function ($query) use ($doi, $titleKey) {
                if ($doi !== null) {
                    $query->where('doi', $doi);
                } elseif ($titleKey !== null) {
                    $query->where('title_key', $titleKey);
                } else {
                    $query->whereRaw('1 = 0');
                }
            })
            ->first();

        return $saved !== null ? (int) $saved->id : null;
    }

    private function ownedProject(Request $request, int $project): ResearchProject
    {
        return $request->user()->researchProjects()->findOrFail($project);
    }

    private function isUuid(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value);
    }
}
