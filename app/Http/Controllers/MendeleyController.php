<?php

namespace App\Http\Controllers;

use App\Jobs\ImportFromMendeley;
use App\Jobs\SaveToMendeley;
use App\Jobs\UploadPdfToMendeley;
use App\Models\MendeleySyncLog;
use App\Models\ResearchProject;
use App\Services\Mendeley\MendeleyRateLimitedException;
use App\Services\Mendeley\MendeleyService;
use App\Services\Mendeley\MendeleyUnavailableException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mendeley integration (Fase 8). The vault holds the OAuth credential;
 * Laravel only triggers sync jobs and records local state. Disconnect is
 * a LOCAL disable — it never revokes the vault credential. When Mendeley
 * is unreachable the endpoints answer 503 with a clear message and the
 * UI falls back to the existing RIS/BibTeX export.
 */
class MendeleyController extends Controller
{
    public function __construct(
        private readonly MendeleyService $service,
    ) {}

    /** Live connection status (cached briefly, see MendeleyService). */
    public function status(Request $request): JsonResponse
    {
        return response()->json($this->service->statusSummary($request->user()));
    }

    /** Force a fresh live check — also the reconnect path after a local disconnect. */
    public function reconnect(Request $request): JsonResponse
    {
        return response()->json($this->service->reconnect($request->user()));
    }

    /** Local disable only; the vault credential stays untouched. */
    public function disconnect(Request $request): JsonResponse
    {
        $connection = $this->service->disconnect($request->user());

        $message = $connection->source === 'oauth'
            ? 'Mendeley diputus dan token akses dihapus dari aplikasi. Hubungkan lagi kapan saja dari dashboard (sinkronisasi otomatis juga berhenti).'
            : 'Mendeley diputus secara lokal. Kredensial di vault tidak dicabut; hubungkan lagi kapan saja dari dashboard.';

        return response()->json([
            'status' => $connection->status,
            'message' => $message,
        ]);
    }

    /** Switch automatic sync to Mendeley on/off for the current user. */
    public function autoSync(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $connection = $this->service->setAutoSync($request->user(), (bool) $data['enabled']);

        return response()->json([
            'status' => $connection->status,
            'auto_sync' => (bool) $connection->auto_sync,
            'message' => $connection->auto_sync
                ? 'Sinkronisasi otomatis ke Mendeley diaktifkan.'
                : 'Sinkronisasi otomatis ke Mendeley dimatikan (tombol "Simpan ke Mendeley" tetap bisa dipakai).',
        ]);
    }

    /**
     * Queue "Save to Mendeley" for one saved paper. 200 when already
     * saved, 202 when queued, 503 when Mendeley is not connected.
     */
    public function save(Request $request, int $project, int $savedPaper): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);
        $saved = $owned->savedPapers()->findOrFail($savedPaper);

        if ($saved->mendeley_document_id !== null) {
            // Retry path (Fase 11): the metadata is already saved, but
            // the PDF upload failed — re-dispatch the upload job ONLY
            // from 'failed'. Any other pdf_status means the upload is
            // done, in flight, or not attempted on this path, and the
            // job itself also guards against duplicates.
            if ($saved->pdf_status === 'failed') {
                UploadPdfToMendeley::dispatch($saved->id);
            }

            return response()->json([
                'status' => 'saved',
                'already_saved' => true,
                'mendeley_document_id' => $saved->mendeley_document_id,
                'pdf_status' => $saved->pdf_status,
                'mendeley_file_id' => $saved->mendeley_file_id,
            ], 200);
        }

        if (! $this->service->isConfigured()) {
            return response()->json([
                'status' => 'not_configured',
                'message' => MendeleyService::NOT_CONFIGURED_MESSAGE,
            ], 503);
        }

        if (! $this->service->isConnected($request->user())) {
            return response()->json([
                'status' => 'unavailable',
                'message' => 'Mendeley tidak terhubung. Hubungkan Mendeley di dashboard terlebih dahulu — atau gunakan ekspor RIS/BibTeX.',
            ], 503);
        }

        $this->service->startSyncLog($request->user(), $owned->id, $saved->id, 'export');
        SaveToMendeley::dispatch($saved->id);

        return response()->json(['status' => 'queued'], 202);
    }

    /** Pollable status for one saved paper's "Save to Mendeley". */
    public function saveStatus(Request $request, int $project, int $savedPaper): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);
        $saved = $owned->savedPapers()->findOrFail($savedPaper);

        if ($saved->mendeley_document_id !== null) {
            return response()->json([
                'status' => 'saved',
                'mendeley_document_id' => $saved->mendeley_document_id,
                'pdf_status' => $saved->pdf_status,
                'mendeley_file_id' => $saved->mendeley_file_id,
            ]);
        }

        $log = MendeleySyncLog::where('user_id', $request->user()->id)
            ->where('direction', 'export')
            ->where('saved_paper_id', $saved->id)
            ->latest('id')
            ->first();

        if ($log === null) {
            return response()->json(['status' => 'none']);
        }

        return response()->json([
            'status' => $log->status,
            'message' => $log->message,
        ]);
    }

    /** Queue an import of the Mendeley library into one project. */
    public function import(Request $request, int $project): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);

        if (! $this->service->isConfigured()) {
            return response()->json([
                'status' => 'not_configured',
                'message' => MendeleyService::NOT_CONFIGURED_MESSAGE,
            ], 503);
        }

        if (! $this->service->isConnected($request->user())) {
            return response()->json([
                'status' => 'unavailable',
                'message' => 'Mendeley tidak terhubung. Hubungkan Mendeley di dashboard terlebih dahulu.',
            ], 503);
        }

        $this->service->startSyncLog($request->user(), $owned->id, null, 'import');
        ImportFromMendeley::dispatch($owned->id);

        return response()->json(['status' => 'queued'], 202);
    }

    /** Pollable status for the latest import into one project. */
    public function importStatus(Request $request, int $project): JsonResponse
    {
        $owned = $this->ownedProject($request, $project);

        $log = MendeleySyncLog::where('user_id', $request->user()->id)
            ->where('direction', 'import')
            ->where('project_id', $owned->id)
            ->latest('id')
            ->first();

        if ($log === null) {
            return response()->json(['status' => 'none']);
        }

        return response()->json([
            'status' => $log->status,
            'imported_count' => $log->imported_count,
            'skipped_count' => $log->skipped_count,
            'failed_count' => $log->failed_count,
            'message' => $log->message,
        ]);
    }

    private function ownedProject(Request $request, int $project): ResearchProject
    {
        return $request->user()->researchProjects()->findOrFail($project);
    }
}
