<?php

namespace App\Services\Mendeley;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Mendeley API client that runs the verified helper (see
 * custom.mendeley/CONNECTOR.md) via Symfony Process and parses its JSON.
 * The helper mints an hsurr: surrogate per call; the runtime swaps in
 * the real access token on egress to api.mendeley.com. No credential is
 * read from any file here, and no token ever appears in a log.
 */
class ProcessMendeleyClient implements MendeleyClientInterface
{
    public function __construct(
        private readonly string $helperPath,
        private readonly int $timeout = 30,
    ) {}

    public function profile(): MendeleyResult
    {
        $result = $this->run(['profile']);

        if (! $result->ok) {
            return $result;
        }

        return MendeleyResult::success($result->status, $result->data['profile'] ?? null);
    }

    public function listDocuments(int $limit = 100): MendeleyResult
    {
        $result = $this->run(['documents', '--limit', (string) max(1, $limit)]);

        if (! $result->ok) {
            return $result;
        }

        return MendeleyResult::success($result->status, $result->data['documents'] ?? []);
    }

    public function getDocument(string $id): MendeleyResult
    {
        $result = $this->run(['document', '--id', $id]);

        if (! $result->ok) {
            return $result;
        }

        return MendeleyResult::success($result->status, $result->data['document'] ?? null);
    }

    public function addDocument(array $payload): MendeleyResult
    {
        $args = ['add-document', '--title', (string) ($payload['title'] ?? '')];

        if (! empty($payload['doi'])) {
            $args[] = '--doi';
            $args[] = (string) $payload['doi'];
        }

        $args[] = '--type';
        $args[] = (string) ($payload['type'] ?? 'journal');

        $result = $this->run($args);

        if (! $result->ok) {
            return $result;
        }

        return MendeleyResult::success($result->status, $result->data['document'] ?? null);
    }

    public function deleteDocument(string $id): MendeleyResult
    {
        return $this->run(['delete-document', '--id', $id]);
    }

    /**
     * File upload is not supported on the vault path in v1 (the helper
     * has no file subcommands; production is OAuth). The service
     * never calls this — it skips the PDF step for non-HTTP clients —
     * so this only exists to satisfy the interface.
     */
    public function listFiles(string $documentId): MendeleyResult
    {
        return MendeleyResult::failure(null, 'Upload PDF tidak didukung pada jalur vault lokal.');
    }

    public function uploadFile(string $documentId, string $path, string $filename): MendeleyResult
    {
        return MendeleyResult::failure(null, 'Upload PDF tidak didukung pada jalur vault lokal.');
    }

    /** @param  list<string>  $args */
    private function run(array $args): MendeleyResult
    {
        if ($this->helperPath === '' || ! is_file($this->helperPath)) {
            Log::warning('mendeley.helper_missing', ['helper' => $this->helperPath]);

            return MendeleyResult::failure(null, 'Helper Mendeley tidak ditemukan di server.');
        }

        $process = new Process(
            array_merge(['python3', $this->helperPath], $args),
            timeout: $this->timeout
        );

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            Log::warning('mendeley.helper_timeout', ['args' => $args[0] ?? null]);

            return MendeleyResult::failure(null, 'Mendeley tidak menjawab tepat waktu, coba lagi nanti.');
        }

        $stdout = trim($process->getOutput());

        if ($stdout === '') {
            Log::warning('mendeley.helper_empty_output', [
                'command' => $args[0] ?? null,
                'exit_code' => $process->getExitCode(),
                'stderr' => mb_substr($process->getErrorOutput(), 0, 300),
            ]);

            return MendeleyResult::failure(null, 'Mendeley tidak memberikan jawaban yang bisa dibaca.');
        }

        $decoded = json_decode($stdout, true);

        if (! is_array($decoded) || ! array_key_exists('status', $decoded)) {
            Log::warning('mendeley.helper_bad_json', ['command' => $args[0] ?? null]);

            return MendeleyResult::failure(null, 'Mendeley tidak memberikan jawaban yang bisa dibaca.');
        }

        $status = (int) $decoded['status'];

        if ($status >= 200 && $status < 300) {
            return MendeleyResult::success($status, $decoded);
        }

        $detail = $decoded['error'] ?? null;
        $message = is_array($detail) && isset($detail['message'])
            ? (string) $detail['message']
            : (is_string($detail) ? $detail : null);

        return match (true) {
            $status === 401 => MendeleyResult::failure($status, 'Akses Mendeley ditolak (sesi berakhir). Hubungkan ulang Mendeley di pengaturan.', unauthorized: true),
            $status === 403 => MendeleyResult::failure($status, 'Mendeley menolak permintaan ini. Periksa izin aplikasi Mendeley.'),
            $status === 404 => MendeleyResult::failure($status, 'Dokumen tidak ditemukan di Mendeley.'),
            $status === 429 => MendeleyResult::failure($status, 'Batas laju Mendeley tercapai, coba lagi nanti.', rateLimited: true),
            default => MendeleyResult::failure($status, $message !== null && $message !== '' ? mb_substr($message, 0, 300) : "Mendeley mengembalikan status {$status}."),
        };
    }
}
