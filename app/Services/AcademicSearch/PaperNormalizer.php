<?php

namespace App\Services\AcademicSearch;

/**
 * Small helpers shared by the provider adapters so every result has the same
 * shape regardless of which API produced it. Nothing here invents metadata:
 * missing fields stay null.
 */
final class PaperNormalizer
{
    /**
     * @param  array<string, mixed>  $paper
     * @return array<string, mixed>
     */
    public static function finish(array $paper): array
    {
        $paper['title'] = isset($paper['title']) && is_string($paper['title'])
            ? trim(preg_replace('/\s+/u', ' ', $paper['title']) ?? '')
            : '';
        $paper['doi'] = self::doi($paper['doi'] ?? null);
        $paper['year'] = isset($paper['year']) && is_numeric($paper['year']) ? (int) $paper['year'] : null;
        $paper['authors'] = array_values(array_filter(
            array_map(
                fn ($author) => is_string($author) ? trim($author) : null,
                (array) ($paper['authors'] ?? [])
            ),
            fn ($author) => is_string($author) && $author !== ''
        ));
        foreach (['type', 'source', 'publisher', 'abstract', 'url', 'pdf_url'] as $field) {
            if (isset($paper[$field]) && is_string($paper[$field])) {
                $paper[$field] = trim($paper[$field]) ?: null;
            } elseif (! array_key_exists($field, $paper)) {
                $paper[$field] = null;
            }
        }

        $paper['pdf_status'] = match (true) {
            ! empty($paper['pdf_url']) => 'available',
            ! empty($paper['url']) || ! empty($paper['doi']) => 'limited',
            default => 'unavailable',
        };

        // Explicit open-access flag from the source API (OpenAlex is_oa,
        // Semantic Scholar openAccessPdf). Unknown stays false — the PDF
        // status above is the honest signal for "a PDF link exists".
        $paper['open_access'] = ! empty($paper['open_access']);

        $paper['key'] = self::key($paper['provider'] ?? '', (string) ($paper['provider_id'] ?? ''));
        $paper['sources'] = [$paper['provider'] ?? 'unknown'];

        return $paper;
    }

    public static function doi(mixed $doi): ?string
    {
        if (! is_string($doi) || trim($doi) === '') {
            return null;
        }

        $clean = preg_replace('~^https?://(dx\.)?doi\.org/~i', '', trim($doi));

        return $clean !== '' ? strtolower($clean) : null;
    }

    /** Normalised title used for deduplication (DOI first, title as fallback). */
    public static function titleKey(mixed $title): ?string
    {
        if (! is_string($title) || trim($title) === '') {
            return null;
        }

        $normalised = strtolower(preg_replace('/[^a-z0-9]+/i', '', $title) ?? '');

        return $normalised !== '' ? $normalised : null;
    }

    public static function key(string $provider, string $providerId): string
    {
        return substr(sha1($provider.'|'.$providerId), 0, 20);
    }
}
