<?php

namespace App\Services\AcademicSearch;

use App\Services\AcademicSearch\Exceptions\ProviderRateLimitedException;
use App\Services\AcademicSearch\Exceptions\ProviderUnavailableException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Metadata Validator (agent dari SPEC): memverifikasi ulang metadata sebuah
 * paper terhadap catatan resmi Crossref (utama) dan OpenAlex.
 *
 * Per-field status: match / mismatch / unverifiable.
 * Overall: verified (semua field yang bisa dicek cocok, minimal DOI + judul),
 * partial (tidak ada yang mismatch, tapi ada yang tidak bisa dicek), atau
 * unverified (catatan tidak ditemukan, ada yang mismatch, atau rate limit).
 *
 * Tidak pernah mengarang metadata: klaim yang tidak bisa dicek dilaporkan
 * sebagai unverifiable, bukan ditebak. Hasil validasi di-cache (TTL di
 * config academic.validation_ttl) supaya panggilan API tetap hemat.
 */
class MetadataValidator
{
    public const STATUS_VERIFIED = 'verified';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_UNVERIFIED = 'unverified';

    public function __construct(private readonly AcademicSearchService $search) {}

    private ?string $lastSource = null;

    /**
     * @param  array<string, mixed>  $paper  normalised provider result
     * @return array<string, mixed>
     */
    public function validate(array $paper): array
    {
        $doi = PaperNormalizer::doi($paper['doi'] ?? null);
        $titleKey = PaperNormalizer::titleKey($paper['title'] ?? null);
        $cacheKey = 'academic-validation:'.($doi !== null ? 'doi:'.$doi : 'title:'.$titleKey);
        $store = $this->store();

        if ($doi !== null || $titleKey !== null) {
            $cached = $store->get($cacheKey);
            if (is_array($cached) && isset($cached['status'])) {
                $cached['cached'] = true;

                return $cached;
            }
        }

        $result = $this->run($paper, $doi);

        $ttl = (int) config('academic.validation_ttl', 86400);
        if ($ttl > 0 && ($doi !== null || $titleKey !== null)) {
            $store->put($cacheKey, $result, $ttl);
        }

        $result['cached'] = false;

        return $result;
    }

    /** @param  array<string, mixed>  $paper */
    private function run(array $paper, ?string $doi): array
    {
        $authoritative = null;
        $source = null;
        $rateLimited = false;
        $error = null;

        try {
            if ($doi !== null) {
                $authoritative = $this->fetchByDoi($doi);
                $source = $authoritative !== null ? $this->lastSource : null;
            }

            if ($authoritative === null && trim((string) ($paper['title'] ?? '')) !== '') {
                $authoritative = $this->findByTitle((string) $paper['title']);
                $source = $authoritative !== null ? 'crossref' : null;
            }
        } catch (ProviderRateLimitedException $exception) {
            $rateLimited = true;
            $error = $exception->getMessage();
            Log::warning('academic.validation.rate_limited', ['doi' => $doi]);
        } catch (\Throwable $exception) {
            report($exception);
            $error = 'Validasi gagal: '.$exception->getMessage();
        }

        if ($rateLimited) {
            return $this->verdict(self::STATUS_UNVERIFIED, $this->unverifiableFields($paper), $source, true, $error);
        }

        if ($authoritative === null) {
            $message = $error ?? ($doi === null
                ? 'Tidak ada DOI untuk verifikasi silang dan judul tidak ditemukan pada Crossref.'
                : 'DOI tidak ditemukan pada Crossref maupun OpenAlex.');

            return $this->verdict(self::STATUS_UNVERIFIED, $this->unverifiableFields($paper), $source, false, $message);
        }

        $fields = $this->compare($paper, $authoritative);

        return $this->verdict($this->overall($fields), $fields, $source, false, null);
    }

    /** Fetch the authoritative record by DOI: Crossref first, OpenAlex next. */
    private function fetchByDoi(string $doi): ?array
    {
        foreach (['crossref', 'openalex'] as $key) {
            try {
                $id = $key === 'openalex' ? 'https://doi.org/'.$doi : $doi;
                $record = $this->search->article($key, $id);
            } catch (ProviderUnavailableException) {
                // A 404 (or other provider failure) just means "try the next source".
                // ProviderRateLimitedException is not caught here: it propagates
                // to run() so the result reports the rate limit honestly.
                continue;
            }

            if ($record !== null) {
                $this->lastSource = $key;

                return $record;
            }
        }

        return null;
    }

    /**
     * Fallback for papers without a DOI: ask Crossref for the title and take
     * the best hit only when the title really matches (>= 0.9 similarity).
     */
    private function findByTitle(string $title): ?array
    {
        $result = $this->search->search([
            'query' => $title,
            'sources' => ['crossref'],
        ]);

        if (($result['providers']['crossref']['status'] ?? null) === 'rate_limited') {
            throw new ProviderRateLimitedException('crossref', (int) ($result['providers']['crossref']['retry_after'] ?? 0), (string) ($result['errors']['crossref'] ?? 'Rate limit saat memvalidasi judul.'));
        }

        $best = null;
        $bestScore = 0.0;

        foreach ((array) ($result['results'] ?? []) as $candidate) {
            $score = $this->titleSimilarity($title, (string) ($candidate['title'] ?? ''));
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $candidate;
            }
        }

        return $bestScore >= 0.9 ? $best : null;
    }

    /**
     * @param  array<string, mixed>  $claimed
     * @param  array<string, mixed>  $authoritative
     * @return array<string, array<string, mixed>>
     */
    private function compare(array $claimed, array $authoritative): array
    {
        $claimedDoi = PaperNormalizer::doi($claimed['doi'] ?? null);
        $authDoi = PaperNormalizer::doi($authoritative['doi'] ?? null);

        $fields['doi'] = $this->field(
            $claimedDoi === null || $authDoi === null ? 'unverifiable' : ($claimedDoi === $authDoi ? 'match' : 'mismatch'),
            $claimedDoi,
            $authDoi
        );

        $titleScore = $this->titleSimilarity((string) ($claimed['title'] ?? ''), (string) ($authoritative['title'] ?? ''));
        $fields['title'] = $this->field(
            trim((string) ($claimed['title'] ?? '')) === '' || trim((string) ($authoritative['title'] ?? '')) === ''
                ? 'unverifiable'
                : ($titleScore >= 0.9 ? 'match' : 'mismatch'),
            $claimed['title'] ?? null,
            $authoritative['title'] ?? null,
            $titleScore
        );

        $claimedAuthors = array_values(array_filter(array_map('strval', (array) ($claimed['authors'] ?? []))));
        $authAuthors = array_values(array_filter(array_map('strval', (array) ($authoritative['authors'] ?? []))));
        $fields['authors'] = $this->field(
            $this->authorsStatus($claimedAuthors, $authAuthors),
            $claimedAuthors,
            $authAuthors,
            $this->authorsRatio($claimedAuthors, $authAuthors)
        );

        $claimedYear = isset($claimed['year']) && is_numeric($claimed['year']) ? (int) $claimed['year'] : null;
        $authYear = isset($authoritative['year']) && is_numeric($authoritative['year']) ? (int) $authoritative['year'] : null;
        $fields['year'] = $this->field(
            $claimedYear === null || $authYear === null ? 'unverifiable' : ($claimedYear === $authYear ? 'match' : 'mismatch'),
            $claimedYear,
            $authYear
        );

        $fields['publisher'] = $this->field(
            $this->publisherStatus($claimed, $authoritative),
            $claimed['publisher'] ?? $claimed['source'] ?? null,
            $authoritative['publisher'] ?? $authoritative['source'] ?? null
        );

        return $fields;
    }

    /** @param array<string, mixed> $paper */
    private function unverifiableFields(array $paper): array
    {
        return [
            'doi' => $this->field('unverifiable', PaperNormalizer::doi($paper['doi'] ?? null), null),
            'title' => $this->field('unverifiable', $paper['title'] ?? null, null),
            'authors' => $this->field('unverifiable', (array) ($paper['authors'] ?? []), []),
            'year' => $this->field('unverifiable', $paper['year'] ?? null, null),
            'publisher' => $this->field('unverifiable', $paper['publisher'] ?? $paper['source'] ?? null, null),
        ];
    }

    /** @param array<string, array<string, mixed>> $fields */
    private function overall(array $fields): string
    {
        foreach ($fields as $field) {
            if (($field['status'] ?? null) === 'mismatch') {
                return self::STATUS_UNVERIFIED;
            }
        }

        $doi = $fields['doi']['status'] ?? 'unverifiable';
        $title = $fields['title']['status'] ?? 'unverifiable';

        if ($doi === 'match' && $title === 'match') {
            foreach ($fields as $field) {
                if (($field['status'] ?? null) === 'unverifiable') {
                    return self::STATUS_PARTIAL;
                }
            }

            return self::STATUS_VERIFIED;
        }

        return self::STATUS_PARTIAL;
    }

    private function titleSimilarity(string $a, string $b): float
    {
        $na = $this->normalise($a);
        $nb = $this->normalise($b);

        if ($na === '' || $nb === '') {
            return 0.0;
        }

        if ($na === $nb) {
            return 1.0;
        }

        similar_text($na, $nb, $percent);

        return $percent / 100;
    }

    /** @param list<string> $claimed @param list<string> $authoritative */
    private function authorsStatus(array $claimed, array $authoritative): string
    {
        if ($claimed === [] || $authoritative === []) {
            return 'unverifiable';
        }

        return $this->authorsRatio($claimed, $authoritative) >= 0.8 ? 'match' : 'mismatch';
    }

    /** @param list<string> $claimed @param list<string> $authoritative */
    private function authorsRatio(array $claimed, array $authoritative): float
    {
        if ($claimed === [] || $authoritative === []) {
            return 0.0;
        }

        $matched = 0;
        foreach ($claimed as $name) {
            if ($this->authorMatches($name, $authoritative)) {
                $matched++;
            }
        }

        return $matched / count($claimed);
    }

    /** @param list<string> $candidates */
    private function authorMatches(string $name, array $candidates): bool
    {
        $needle = $this->normalise($name);
        if ($needle === '') {
            return false;
        }

        $needleTokens = explode(' ', $needle);

        foreach ($candidates as $candidate) {
            $haystack = $this->normalise((string) $candidate);
            if ($haystack === '') {
                continue;
            }

            if ($haystack === $needle) {
                return true;
            }

            $haystackTokens = explode(' ', $haystack);

            // Token subset either way: "Siti Aminah" vs "Aminah, Siti".
            if (count(array_diff($needleTokens, $haystackTokens)) === 0
                || count(array_diff($haystackTokens, $needleTokens)) === 0) {
                return true;
            }

            // Surname + first initial: "S. Aminah" vs "Siti Aminah".
            $lastNeedle = end($needleTokens);
            $lastHaystack = end($haystackTokens);
            if ($lastNeedle === $lastHaystack
                && str_starts_with($haystackTokens[0], mb_substr($needleTokens[0], 0, 1))) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $claimed @param array<string, mixed> $authoritative */
    private function publisherStatus(array $claimed, array $authoritative): string
    {
        $claimedText = $this->normalise((string) ($claimed['publisher'] ?? $claimed['source'] ?? ''));
        $authPublisher = $this->normalise((string) ($authoritative['publisher'] ?? ''));
        $authSource = $this->normalise((string) ($authoritative['source'] ?? ''));

        if ($claimedText === '' || ($authPublisher === '' && $authSource === '')) {
            return 'unverifiable';
        }

        foreach ([$authPublisher, $authSource] as $auth) {
            if ($auth === '') {
                continue;
            }

            if (str_contains($auth, $claimedText) || str_contains($claimedText, $auth)) {
                return 'match';
            }
        }

        return 'mismatch';
    }

    private function normalise(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = (string) preg_replace('/[^a-z0-9]+/u', ' ', $value);
        $value = (string) preg_replace('/\s+/u', ' ', $value);

        return trim($value);
    }

    private function field(string $status, mixed $claimed, mixed $authoritative, mixed $score = null): array
    {
        $field = [
            'status' => $status,
            'claimed' => $claimed,
            'authoritative' => $authoritative,
        ];

        if ($score !== null) {
            $field['score'] = round((float) $score, 2);
        }

        return $field;
    }

    /** @param array<string, array<string, mixed>> $fields */
    private function verdict(string $status, array $fields, ?string $source, bool $rateLimited, ?string $error): array
    {
        return [
            'status' => $status,
            'source' => $source,
            'rate_limited' => $rateLimited,
            'error' => $error,
            'checked_at' => now()->toIso8601String(),
            'fields' => $fields,
            'cached' => false,
        ];
    }

    private function store(): CacheRepository
    {
        return Cache::store(config('academic.cache_store'));
    }
}
