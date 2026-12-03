<?php

namespace App\Services\AiAnalysis;

use App\Models\Paper;
use App\Models\PaperFullText;
use App\Services\AcademicSearch\AcademicApiClient;
use App\Services\AcademicSearch\Exceptions\ProviderRateLimitedException;
use App\Services\AcademicSearch\Exceptions\ProviderUnavailableException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Legal full-text fetcher (Fase 7).
 *
 * A PDF is downloaded ONLY from a legal open-access location:
 *  1. the paper's stored pdf_url, which providers only fill from OA
 *     locations (OpenAlex best_oa_location, Semantic Scholar
 *     openAccessPdf) and only when the record is flagged open access;
 *  2. a fresh Unpaywall lookup by DOI (no API key, mailto only), which
 *     is honoured only when it reports the work as open access and
 *     gives a PDF URL.
 *
 * Paywalled content, Sci-Hub, and any other piracy source are never
 * touched. Downloads are capped (max_pdf_mb) and streamed to a temp
 * file so RAM stays safe; text is extracted with pdftotext. Every
 * failure is recorded on the PaperFullText row with an honest reason
 * ('failed' for errors, 'unavailable' when no legal OA PDF exists) —
 * the analysis layer then falls back to abstract/metadata scope.
 *
 * Fallback: a stored provider link is not always downloadable — e.g.
 * nature.com's OpenAlex pdf_url goes through an idp transit redirect
 * that hangs for server-side clients, while Unpaywall points at the
 * direct publisher PDF. When the provider download fails and the paper
 * has a DOI, the service tries Unpaywall's URL as a second legal
 * attempt before giving up. Both attempts are legal OA sources.
 */
class FullTextService
{
    public function __construct(
        private readonly AcademicApiClient $client,
        private readonly PdfTextExtractor $extractor,
    ) {}

    /**
     * Resolve the legal OA PDF URL for a paper.
     *
     * @return array{url: string, source: string}|null null when no legal OA PDF is known
     *
     * @throws ProviderRateLimitedException when Unpaywall rate-limits us
     */
    public function resolvePdfUrl(Paper $paper): ?array
    {
        if ($paper->open_access && is_string($paper->pdf_url) && $this->isHttpUrl($paper->pdf_url)) {
            return ['url' => $paper->pdf_url, 'source' => 'provider'];
        }

        if ($paper->doi !== null && trim($paper->doi) !== '') {
            return $this->resolveViaUnpaywall($paper->doi);
        }

        return null;
    }

    /**
     * Download the legal OA PDF for a paper to $path (streamed,
     * size-capped). The same rules as fetch(): provider URL first,
     * then a lazy Unpaywall lookup as fallback — OA only, never
     * paywall or piracy. Does NOT touch any PaperFullText row, so
     * callers that stream the file straight to the user (journal
     * download) can use it too.
     *
     * @return array{source: string, url: string}|array{error: string, unavailable?: bool}
     *
     * @throws ProviderRateLimitedException when Unpaywall rate-limits us
     */
    public function download(Paper $paper, string $path): array
    {
        try {
            $resolved = $this->resolvePdfUrl($paper);
        } catch (ProviderUnavailableException $exception) {
            Log::warning('ai.fulltext.unpaywall_failed', [
                'paper_id' => $paper->id,
                'message' => $exception->getMessage(),
            ]);

            return ['error' => 'Gagal memeriksa Unpaywall: '.$exception->getMessage()];
        }

        if ($resolved === null) {
            return [
                'error' => 'Tidak ada PDF open access untuk paper ini (bukan open access, atau tidak ada tautan PDF pada metadata).',
                'unavailable' => true,
            ];
        }

        // Download attempts: the resolved URL first. Only if it fails and
        // it came from the provider (and the paper has a DOI) do we look
        // up Unpaywall's URL as a fallback (see class docblock) — the
        // lookup is lazy so a successful provider download costs no
        // extra API call.
        $attempts = [$resolved];
        $fallbackLookedUp = false;
        $errors = [];
        $index = 0;

        while ($index < count($attempts)) {
            $attempt = $attempts[$index];
            $index++;

            $error = $this->downloadPdf($attempt['url'], $path);

            if ($error === null) {
                return ['source' => $attempt['source'], 'url' => $attempt['url']];
            }

            $errors[] = $attempt['source'].': '.$error;

            if (! $fallbackLookedUp && $attempt['source'] === 'provider' && ! empty($paper->doi)) {
                $fallbackLookedUp = true;

                try {
                    $fallback = $this->resolveViaUnpaywall($paper->doi);
                    if ($fallback !== null && $fallback['url'] !== $resolved['url']) {
                        $attempts[] = $fallback;
                    }
                } catch (ProviderUnavailableException $exception) {
                    Log::warning('ai.fulltext.unpaywall_fallback_failed', [
                        'paper_id' => $paper->id,
                        'message' => $exception->getMessage(),
                    ]);
                }
            }
        }

        if (count($errors) > 1) {
            return ['error' => 'Semua sumber PDF gagal — '.implode(' | ', $errors)];
        }

        return ['error' => $errors[0] ?? 'Gagal mengunduh PDF.'];
    }

    /**
     * Fetch + extract the full text for one PaperFullText row and persist
     * the honest outcome. Throws only for rate limits (the job releases
     * the work back to the queue); every other failure is recorded.
     *
     * @throws ProviderRateLimitedException
     */
    public function fetch(PaperFullText $record): void
    {
        $paper = $record->paper;
        $record->update(['status' => 'running', 'error_message' => null]);

        $pdfPath = tempnam(sys_get_temp_dir(), 'oa-pdf-');
        $txtPath = $pdfPath.'.txt';

        try {
            $downloaded = $this->download($paper, $pdfPath);

            if (isset($downloaded['error'])) {
                $record->update([
                    'status' => ! empty($downloaded['unavailable']) ? 'unavailable' : 'failed',
                    'error_message' => $downloaded['error'],
                ]);

                return;
            }

            $record->update([
                'status' => 'running',
                'error_message' => null,
                'source' => $downloaded['source'],
                'source_url' => $downloaded['url'],
            ]);

            if (! $this->extractor->available()) {
                $record->update([
                    'status' => 'failed',
                    'error_message' => 'Ekstraktor PDF (pdftotext) tidak tersedia di server.',
                ]);

                return;
            }

            $text = $this->extractor->extract($pdfPath, $txtPath);
            if ($text === null) {
                $record->update([
                    'status' => 'failed',
                    'error_message' => 'Gagal mengekstrak teks dari PDF (file rusak atau tidak berisi teks).',
                ]);

                return;
            }

            $minChars = PaperFullText::minChars();
            if (mb_strlen($text) < $minChars) {
                $record->update([
                    'status' => 'failed',
                    'error_message' => 'Teks yang berhasil diekstrak terlalu pendek ('.number_format(mb_strlen($text)).' karakter, minimal '.number_format($minChars).') — PDF mungkin hasil pindaian tanpa teks.',
                ]);

                return;
            }

            $maxStored = max(1000, (int) config('ai.full_text.max_stored_chars', 300000));
            if (mb_strlen($text) > $maxStored) {
                $text = mb_substr($text, 0, $maxStored);
            }

            $record->update([
                'status' => 'ready',
                'text' => $text,
                'text_chars' => mb_strlen($text),
                'error_message' => null,
            ]);
        } finally {
            if (is_string($pdfPath)) {
                @unlink($pdfPath);
            }
            if (is_string($txtPath)) {
                @unlink($txtPath);
            }
        }
    }

    /**
     * Unpaywall lookup by DOI. Returns the OA PDF location only when the
     * work is open access; null when there is no record or it is not OA.
     *
     * @return array{url: string, source: string}|null
     *
     * @throws ProviderRateLimitedException
     * @throws ProviderUnavailableException on non-404 transport/API errors
     */
    public function resolveViaUnpaywall(string $doi): ?array
    {
        $settings = (array) config('academic.providers.unpaywall', []);
        $mailto = (string) ($settings['mailto'] ?? '');
        if ($mailto === '' || ($settings['enabled'] ?? true) === false) {
            return null;
        }

        $url = rtrim((string) ($settings['base_url'] ?? 'https://api.unpaywall.org/v2'), '/')
            .'/'.rawurlencode(trim($doi));

        try {
            $body = $this->client->get('unpaywall', $url, ['email' => $mailto]);
        } catch (ProviderUnavailableException $exception) {
            // 404 = Unpaywall has no record for this DOI: not an error.
            if ($exception->status === 404) {
                return null;
            }

            throw $exception;
        }

        if (empty($body['is_oa'])) {
            return null;
        }

        $pdf = $body['best_oa_location']['url_for_pdf'] ?? null;
        if (! is_string($pdf) || ! $this->isHttpUrl($pdf)) {
            return null;
        }

        return ['url' => $pdf, 'source' => 'unpaywall'];
    }

    /**
     * Download a PDF to $path (streamed, size-capped). Null on success,
     * otherwise the honest error message. Same rules as the old private
     * helper, but without a PaperFullText row so the journal-download
     * route can reuse it.
     */
    private function downloadPdf(string $url, string $pdfPath): ?string
    {
        $timeout = max(10, (int) config('ai.full_text.download_timeout', 60));
        $maxBytes = max(1, (int) config('ai.full_text.max_pdf_mb', 20)) * 1024 * 1024;

        try {
            $response = Http::timeout($timeout)
                ->connectTimeout(min(15, $timeout))
                ->withHeaders(['User-Agent' => (string) config('ai.full_text.user_agent', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36')])
                ->sink($pdfPath)
                ->get($url);
        } catch (\Throwable $exception) {
            Log::warning('ai.fulltext.download_failed', [
                'url' => $url,
                'message' => $exception->getMessage(),
            ]);

            return 'Gagal mengunduh PDF: '.mb_substr($exception->getMessage(), 0, 300);
        }

        if (! $response->successful()) {
            return 'Unduhan PDF gagal (HTTP '.$response->status().').';
        }

        $contentType = strtolower((string) $response->header('Content-Type'));
        if ($contentType !== '' && str_contains($contentType, 'text/html')) {
            return 'Tautan mengarah ke halaman web, bukan file PDF.';
        }

        $size = is_file($pdfPath) ? filesize($pdfPath) : 0;
        if ($size === false || $size === 0) {
            return 'File PDF yang diunduh kosong.';
        }

        if ($size > $maxBytes) {
            return 'PDF terlalu besar ('.number_format($size / 1048576, 1).' MB, batas '.(int) config('ai.full_text.max_pdf_mb', 20).' MB).';
        }

        return null;
    }

    private function isHttpUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true);
    }
}
