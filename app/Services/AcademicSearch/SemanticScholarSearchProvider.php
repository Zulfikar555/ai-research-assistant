<?php

namespace App\Services\AcademicSearch;

use App\Contracts\AcademicSearchProvider;

class SemanticScholarSearchProvider implements AcademicSearchProvider
{
    private const FIELDS = 'paperId,title,authors,year,abstract,externalIds,publicationTypes,venue,url,openAccessPdf,publicationVenue';

    public function __construct(private readonly AcademicApiClient $client) {}

    public function key(): string
    {
        return 'semantic_scholar';
    }

    public function label(): string
    {
        return 'Semantic Scholar';
    }

    public function search(array $criteria): array
    {
        $settings = (array) config('academic.providers.semantic_scholar');
        $query = [
            'query' => (string) $criteria['query'],
            'limit' => min(100, (int) config('academic.per_provider', 20)),
            'fields' => self::FIELDS,
        ];

        if (! empty($criteria['year_from']) || ! empty($criteria['year_to'])) {
            $query['year'] = ($criteria['year_from'] ?? '').'-'.($criteria['year_to'] ?? '');
        }

        $body = $this->client->get('semantic_scholar', $settings['base_url'], $query, $this->headers($settings));

        if (isset($body['error'])) {
            throw new \App\Services\AcademicSearch\Exceptions\ProviderUnavailableException(
                'semantic_scholar',
                'Semantic Scholar: '.(is_string($body['error']) ? $body['error'] : 'permintaan ditolak.')
            );
        }

        $papers = [];
        foreach ((array) ($body['data'] ?? []) as $item) {
            if (is_array($item) && ($paper = $this->map($item)) !== null) {
                $papers[] = $paper;
            }
        }

        return $papers;
    }

    public function article(string $id): ?array
    {
        $settings = (array) config('academic.providers.semantic_scholar');
        $identifier = trim($id);
        if ($identifier === '') {
            return null;
        }

        $url = rtrim((string) ($settings['article_url'] ?? ''), '/').'/'.rawurlencode($identifier);
        $body = $this->client->get('semantic_scholar', $url, ['fields' => self::FIELDS], $this->headers($settings));

        return $this->map($body);
    }

    /** @return array<string, string> */
    private function headers(array $settings): array
    {
        return empty($settings['api_key']) ? [] : ['x-api-key' => (string) $settings['api_key']];
    }

    /** @param array<string, mixed> $item */
    private function map(array $item): ?array
    {
        $title = $item['title'] ?? null;
        if (! is_string($title) || trim($title) === '') {
            return null;
        }

        $types = $item['publicationTypes'] ?? null;

        return PaperNormalizer::finish([
            'provider' => 'semantic_scholar',
            'provider_id' => $item['paperId'] ?? null,
            'title' => $title,
            'authors' => array_map(
                fn ($author) => $author['name'] ?? null,
                (array) ($item['authors'] ?? [])
            ),
            'year' => $item['year'] ?? null,
            'doi' => $item['externalIds']['DOI'] ?? null,
            'type' => is_array($types) ? implode(', ', $types) : null,
            'source' => $item['venue'] ?? ($item['publicationVenue']['name'] ?? null),
            'publisher' => null,
            'abstract' => $item['abstract'] ?? null,
            'url' => $item['url'] ?? null,
            'pdf_url' => $item['openAccessPdf']['url'] ?? null,
            'open_access' => ! empty($item['openAccessPdf']['url']),
            'original_metadata' => [
                'source' => 'Semantic Scholar',
                'paperId' => $item['paperId'] ?? null,
                'externalIds' => $item['externalIds'] ?? [],
                'publicationTypes' => $types,
                'venue' => $item['venue'] ?? null,
                'year' => $item['year'] ?? null,
                'citationCount' => $item['citationCount'] ?? null,
            ],
        ]);
    }
}
