<?php

namespace App\Services\AcademicSearch;

use App\Contracts\AcademicSearchProvider;
use App\Services\AcademicSearch\Exceptions\ProviderRateLimitedException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fans a search out to every selected provider, then merges duplicates by DOI
 * (falling back to a normalised title), applies the user's filters and reports
 * per-provider status so the UI can distinguish "no results" from "rate limited".
 */
class AcademicSearchService
{
    /** @param list<AcademicSearchProvider> $providers */
    public function __construct(private readonly array $providers) {}

    /**
     * @param  array<string, mixed>  $criteria
     * @return array{
     *     results: list<array<string, mixed>>,
     *     errors: array<string, string>,
     *     providers: array<string, array<string, mixed>>,
     *     total: int
     * }
     */
    public function search(array $criteria): array
    {
        $byKey = [];
        foreach ($this->providers as $provider) {
            $byKey[$provider->key()] = $provider;
        }

        $selected = array_values(array_filter(
            (array) ($criteria['sources'] ?? []),
            fn ($key) => is_string($key) && isset($byKey[$key])
        ));
        if ($selected === []) {
            $selected = array_keys($byKey);
        }

        $merged = [];
        $errors = [];
        $statuses = [];

        foreach (array_unique($selected) as $key) {
            $provider = $byKey[$key];

            if (! config("academic.providers.{$key}.enabled", true)) {
                $statuses[$key] = ['status' => 'disabled', 'count' => 0, 'message' => 'Sumber dinonaktifkan.'];
                continue;
            }

            try {
                $papers = $provider->search($criteria);
            } catch (ProviderRateLimitedException $exception) {
                $errors[$key] = $exception->getMessage();
                $statuses[$key] = [
                    'status' => 'rate_limited',
                    'count' => 0,
                    'message' => $exception->getMessage(),
                    'retry_after' => $exception->retryAfter,
                ];
                Log::warning('academic.search.rate_limited', ['provider' => $key]);

                continue;
            } catch (Throwable $exception) {
                $errors[$key] = $exception->getMessage();
                $statuses[$key] = ['status' => 'error', 'count' => 0, 'message' => $exception->getMessage()];
                Log::warning('academic.search.failed', ['provider' => $key, 'message' => $exception->getMessage()]);

                continue;
            }

            $kept = 0;
            foreach ($papers as $paper) {
                if (! $this->matchesFilters($paper, $criteria)) {
                    continue;
                }
                $kept++;
                $this->merge($merged, $paper);
            }

            $statuses[$key] = [
                'status' => 'ok',
                'count' => $kept,
                'message' => $kept === 0 ? 'Tidak ada hasil yang cocok.' : null,
            ];
        }

        $results = array_values($merged);
        usort($results, fn ($a, $b) => [$b['year'] ?? 0, $a['title'] ?? ''] <=> [$a['year'] ?? 0, $b['title'] ?? '']);

        return [
            'results' => $results,
            'errors' => $errors,
            'providers' => $statuses,
            'total' => count($results),
        ];
    }

    /** @return array<string, mixed>|null */
    public function article(string $providerKey, string $id): ?array
    {
        foreach ($this->providers as $provider) {
            if ($provider->key() === $providerKey) {
                return $provider->article($id);
            }
        }

        return null;
    }

    /** @return list<array{key: string, label: string}> */
    public static function providerOptions(): array
    {
        return [
            ['key' => 'openalex', 'label' => 'OpenAlex'],
            ['key' => 'crossref', 'label' => 'Crossref'],
            ['key' => 'semantic_scholar', 'label' => 'Semantic Scholar'],
        ];
    }

    /** @return list<string> */
    public static function providerKeys(): array
    {
        return array_column(self::providerOptions(), 'key');
    }

    /**
     * Merge one paper into the accumulator, combining duplicates.
     *
     * @param  array<string, array<string, mixed>>  $merged
     * @param  array<string, mixed>  $paper
     */
    private function merge(array &$merged, array $paper): void
    {
        $doi = $paper['doi'] ?? null;
        $titleKey = PaperNormalizer::titleKey($paper['title'] ?? null);
        $identity = $doi !== null ? 'doi:'.$doi : ($titleKey !== null ? 'title:'.$titleKey : null);

        if ($identity === null) {
            return;
        }

        if (! isset($merged[$identity])) {
            $paper['provider_ids'] = [$paper['provider'] => (string) ($paper['provider_id'] ?? '')];
            $merged[$identity] = $paper;

            return;
        }

        $existing = $merged[$identity];

        $existing['sources'] = array_values(array_unique(array_merge($existing['sources'] ?? [], $paper['sources'] ?? [])));
        $existing['provider_ids'] = array_merge($existing['provider_ids'] ?? [], [
            $paper['provider'] => (string) ($paper['provider_id'] ?? ''),
        ]);

        foreach (['abstract', 'pdf_url', 'publisher', 'source', 'type', 'url', 'year'] as $field) {
            if (empty($existing[$field]) && ! empty($paper[$field])) {
                $existing[$field] = $paper[$field];
            }
        }

        if (count($paper['authors'] ?? []) > count($existing['authors'] ?? [])) {
            $existing['authors'] = $paper['authors'];
        }

        if (($existing['pdf_status'] ?? '') !== 'available' && ($paper['pdf_status'] ?? '') === 'available') {
            $existing['pdf_status'] = 'available';
            $existing['pdf_url'] = $paper['pdf_url'];
        }

        $existing['original_metadata'] = array_merge(
            (array) ($existing['original_metadata'] ?? []),
            [(string) $paper['provider'] => (array) ($paper['original_metadata'] ?? [])]
        );

        $merged[$identity] = $existing;
    }

    /** @param array<string, mixed> $paper */
    private function matchesFilters(array $paper, array $criteria): bool
    {
        if (! empty($criteria['year_from'])) {
            if (! is_numeric($paper['year'] ?? null) || $paper['year'] < (int) $criteria['year_from']) {
                return false;
            }
        }

        if (! empty($criteria['year_to'])) {
            if (! is_numeric($paper['year'] ?? null) || $paper['year'] > (int) $criteria['year_to']) {
                return false;
            }
        }

        if (! empty($criteria['doi'])) {
            $needle = (string) PaperNormalizer::doi($criteria['doi']);
            if ($needle === '' || ! str_contains((string) ($paper['doi'] ?? ''), $needle)) {
                return false;
            }
        }

        if (! empty($criteria['author'])) {
            $haystack = mb_strtolower(implode(' ', (array) ($paper['authors'] ?? [])));
            if (! str_contains($haystack, mb_strtolower((string) $criteria['author']))) {
                return false;
            }
        }

        if (! empty($criteria['type'])) {
            if (! str_contains(mb_strtolower((string) ($paper['type'] ?? '')), mb_strtolower((string) $criteria['type']))) {
                return false;
            }
        }

        if (! empty($criteria['source'])) {
            $haystack = mb_strtolower((string) ($paper['source'] ?? '').' '.(string) ($paper['publisher'] ?? ''));
            if (! str_contains($haystack, mb_strtolower((string) $criteria['source']))) {
                return false;
            }
        }

        return true;
    }
}
