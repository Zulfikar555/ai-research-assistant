<?php

namespace App\Services\AcademicSearch;

use App\Contracts\AcademicSearchProvider;

class OpenAlexSearchProvider implements AcademicSearchProvider
{
    public function __construct(private readonly AcademicApiClient $client) {}

    public function key(): string
    {
        return 'openalex';
    }

    public function label(): string
    {
        return 'OpenAlex';
    }

    public function search(array $criteria): array
    {
        $settings = (array) config('academic.providers.openalex');
        $query = [
            'search' => (string) $criteria['query'],
            'per-page' => (int) config('academic.per_provider', 20),
        ];

        if (! empty($settings['mailto'])) {
            $query['mailto'] = $settings['mailto'];
        }

        $filters = [];
        if (! empty($criteria['year_from'])) {
            $filters[] = 'publication_year:>='.(int) $criteria['year_from'];
        }
        if (! empty($criteria['year_to'])) {
            $filters[] = 'publication_year:<='.(int) $criteria['year_to'];
        }
        if ($filters !== []) {
            $query['filter'] = implode(',', $filters);
        }

        $body = $this->client->get('openalex', $settings['base_url'], $query);

        $papers = [];
        foreach ((array) ($body['results'] ?? []) as $item) {
            if (is_array($item) && ($paper = $this->map($item)) !== null) {
                $papers[] = $paper;
            }
        }

        return $papers;
    }

    public function article(string $id): ?array
    {
        $settings = (array) config('academic.providers.openalex');
        $identifier = trim((string) preg_replace('~^https?://api\.openalex\.org/works/~i', '', $id));
        if ($identifier === '') {
            return null;
        }

        $url = rtrim((string) $settings['base_url'], '/').'/'.rawurlencode($identifier);
        $body = $this->client->get('openalex', $url, array_filter(['mailto' => $settings['mailto'] ?? null]));

        return $this->map($body);
    }

    /** @param array<string, mixed> $item */
    private function map(array $item): ?array
    {
        $title = $item['title'] ?? $item['display_name'] ?? null;
        if (! is_string($title) || trim($title) === '') {
            return null;
        }

        $source = $item['primary_location']['source']['display_name'] ?? null;
        $doi = is_string($item['doi'] ?? null) ? $item['doi'] : null;
        $locations = is_array($item['locations'] ?? null) ? $item['locations'] : [];

        $landing = $item['primary_location']['landing_page_url'] ?? null;
        $pdf = $item['best_oa_location']['pdf_url'] ?? null;
        if ($pdf === null) {
            foreach ($locations as $location) {
                if (is_array($location) && ! empty($location['pdf_url'])) {
                    $pdf = $location['pdf_url'];
                    break;
                }
            }
        }
        if ($landing === null) {
            foreach ($locations as $location) {
                if (is_array($location) && ! empty($location['landing_page_url'])) {
                    $landing = $location['landing_page_url'];
                    break;
                }
            }
        }

        return PaperNormalizer::finish([
            'provider' => 'openalex',
            'provider_id' => isset($item['id']) ? basename((string) $item['id']) : null,
            'title' => $title,
            'authors' => array_map(
                fn ($authorship) => $authorship['author']['display_name'] ?? null,
                (array) ($item['authorships'] ?? [])
            ),
            'year' => $item['publication_year'] ?? null,
            'doi' => $doi,
            'type' => $item['type'] ?? null,
            'source' => $source,
            'publisher' => $source,
            'abstract' => $this->abstract($item['abstract_inverted_index'] ?? null),
            'url' => $landing ?? $doi,
            'pdf_url' => $pdf,
            'open_access' => (bool) ($item['open_access']['is_oa'] ?? false),
            'original_metadata' => [
                'source' => 'OpenAlex',
                'id' => $item['id'] ?? null,
                'doi' => $doi,
                'type' => $item['type'] ?? null,
                'publication_year' => $item['publication_year'] ?? null,
                'venue' => $source,
                'is_oa' => $item['open_access']['is_oa'] ?? null,
                'cited_by_count' => $item['cited_by_count'] ?? null,
            ],
        ]);
    }

    private function abstract(mixed $index): ?string
    {
        if (! is_array($index) || $index === []) {
            return null;
        }

        $words = [];
        foreach ($index as $word => $positions) {
            foreach ((array) $positions as $position) {
                $words[(int) $position] = (string) $word;
            }
        }

        if ($words === []) {
            return null;
        }

        ksort($words);

        return implode(' ', $words);
    }
}
