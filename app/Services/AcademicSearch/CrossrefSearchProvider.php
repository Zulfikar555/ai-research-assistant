<?php

namespace App\Services\AcademicSearch;

use App\Contracts\AcademicSearchProvider;

class CrossrefSearchProvider implements AcademicSearchProvider
{
    public function __construct(private readonly AcademicApiClient $client) {}

    public function key(): string
    {
        return 'crossref';
    }

    public function label(): string
    {
        return 'Crossref';
    }

    public function search(array $criteria): array
    {
        $settings = (array) config('academic.providers.crossref');
        $query = [
            'query.bibliographic' => (string) $criteria['query'],
            'rows' => (int) config('academic.per_provider', 20),
            'select' => 'DOI,title,author,issued,published-print,published-online,type,container-title,publisher,abstract,URL,link',
        ];

        if (! empty($settings['mailto'])) {
            $query['mailto'] = $settings['mailto'];
        }
        if (! empty($criteria['author'])) {
            $query['query.author'] = (string) $criteria['author'];
        }

        $filters = [];
        if (! empty($criteria['year_from'])) {
            $filters[] = 'from-pub-date:'.(int) $criteria['year_from'].'-01-01';
        }
        if (! empty($criteria['year_to'])) {
            $filters[] = 'until-pub-date:'.(int) $criteria['year_to'].'-12-31';
        }
        if (! empty($criteria['doi'])) {
            $filters[] = 'doi:'.PaperNormalizer::doi($criteria['doi']);
        }
        if ($filters !== []) {
            $query['filter'] = implode(',', $filters);
        }

        $body = $this->client->get('crossref', $settings['base_url'], $query);

        $papers = [];
        foreach ((array) ($body['message']['items'] ?? []) as $item) {
            if (is_array($item) && ($paper = $this->map($item)) !== null) {
                $papers[] = $paper;
            }
        }

        return $papers;
    }

    public function article(string $id): ?array
    {
        $settings = (array) config('academic.providers.crossref');
        $doi = PaperNormalizer::doi($id);
        if ($doi === null) {
            return null;
        }

        $url = rtrim((string) $settings['base_url'], '/').'/'.rawurlencode($doi);
        $body = $this->client->get('crossref', $url, array_filter(['mailto' => $settings['mailto'] ?? null]));

        $item = $body['message'] ?? null;

        return is_array($item) ? $this->map($item) : null;
    }

    /** @param array<string, mixed> $item */
    private function map(array $item): ?array
    {
        $title = $item['title'][0] ?? null;
        if (! is_string($title) || trim($title) === '') {
            return null;
        }

        $dates = [
            $item['issued']['date-parts'][0] ?? null,
            $item['published-print']['date-parts'][0] ?? null,
            $item['published-online']['date-parts'][0] ?? null,
            $item['created']['date-parts'][0] ?? null,
        ];
        $year = null;
        foreach ($dates as $parts) {
            if (is_array($parts) && isset($parts[0]) && is_numeric($parts[0])) {
                $year = (int) $parts[0];
                break;
            }
        }

        $authors = array_map(function ($author) {
            if (! is_array($author)) {
                return null;
            }

            return trim(implode(' ', array_filter([$author['given'] ?? null, $author['family'] ?? null]))) ?: null;
        }, (array) ($item['author'] ?? []));

        $pdf = null;
        foreach ((array) ($item['link'] ?? []) as $link) {
            if (is_array($link) && ($link['content-type'] ?? '') === 'application/pdf' && ! empty($link['URL'])) {
                $pdf = $link['URL'];
                break;
            }
        }

        return PaperNormalizer::finish([
            'provider' => 'crossref',
            'provider_id' => $item['DOI'] ?? null,
            'title' => $title,
            'authors' => $authors,
            'year' => $year,
            'doi' => $item['DOI'] ?? null,
            'type' => $item['type'] ?? null,
            'source' => $item['container-title'][0] ?? null,
            'publisher' => $item['publisher'] ?? null,
            'abstract' => isset($item['abstract']) ? strip_tags((string) $item['abstract']) : null,
            'url' => $item['URL'] ?? null,
            'pdf_url' => $pdf,
            'original_metadata' => [
                'source' => 'Crossref',
                'DOI' => $item['DOI'] ?? null,
                'type' => $item['type'] ?? null,
                'publisher' => $item['publisher'] ?? null,
                'container-title' => $item['container-title'] ?? [],
                'issued' => $item['issued'] ?? null,
                'URL' => $item['URL'] ?? null,
            ],
        ]);
    }
}
