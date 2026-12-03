<?php

namespace App\Services\AcademicSearch;

use App\Models\Paper;

/**
 * Citation Agent (Fase 5): generates RIS and BibTeX files from papers that
 * are already stored in a project. Only stored metadata is exported — fields
 * that are missing are skipped, never invented.
 */
final class ExportService
{
    public const FORMATS = ['ris', 'bibtex'];

    public const CONTENT_TYPES = [
        'ris' => 'application/x-research-info-systems',
        'bibtex' => 'application/x-bibtex',
    ];

    public const EXTENSIONS = [
        'ris' => 'ris',
        'bibtex' => 'bib',
    ];

    /**
     * @param  iterable<Paper>  $papers
     */
    public function toRis(iterable $papers): string
    {
        $records = [];

        foreach ($papers as $paper) {
            $lines = ['TY  - JOUR'];

            foreach ($paper->authors ?? [] as $author) {
                $lines[] = 'AU  - '.$this->risAuthor((string) $author);
            }

            $this->risLine($lines, 'TI', $paper->title);
            $this->risLine($lines, 'JO', $paper->source ?: $paper->publisher);
            $this->risLine($lines, 'PY', $paper->year !== null ? (string) $paper->year : null);
            $this->risLine($lines, 'DO', $paper->doi);
            $this->risLine($lines, 'UR', $this->paperUrl($paper));
            $this->risLine($lines, 'AB', $paper->abstract);

            $lines[] = 'ER  - ';

            $records[] = implode("\n", $lines);
        }

        return $records === [] ? '' : implode("\n\n", $records)."\n";
    }

    /**
     * @param  iterable<Paper>  $papers
     */
    public function toBibtex(iterable $papers): string
    {
        $usedKeys = [];
        $entries = [];

        foreach ($papers as $paper) {
            $key = $this->bibtexKey($paper, $usedKeys);

            $fields = [
                'author' => $this->bibtexAuthors($paper->authors ?? []),
                'title' => $paper->title,
                'journal' => $paper->source ?: $paper->publisher,
                'year' => $paper->year !== null ? (string) $paper->year : null,
                'doi' => $paper->doi,
                'url' => $this->paperUrl($paper),
                'abstract' => $paper->abstract,
            ];

            $lines = ["@article{{$key},"];

            foreach ($fields as $name => $value) {
                if ($value === null || trim($value) === '') {
                    continue;
                }

                $lines[] = "  {$name} = {".$this->bibtexEscape($value).'},';
            }

            $lines[] = '}';

            $entries[] = implode("\n", $lines);
        }

        return $entries === [] ? '' : implode("\n\n", $entries)."\n";
    }

    /** @param  array<int, string>  $lines */
    private function risLine(array &$lines, string $tag, ?string $value): void
    {
        if ($value === null || trim($value) === '') {
            return;
        }

        $lines[] = $tag.'  - '.trim($value);
    }

    /**
     * RIS authors are "Family, Given". Stored authors are "Given Family"
     * (provider normalisation), so the last token becomes the family name.
     * A value that already carries a comma, or a single token, is kept as-is.
     */
    private function risAuthor(string $author): string
    {
        $author = trim(preg_replace('/\s+/u', ' ', $author) ?? '');

        if ($author === '' || str_contains($author, ',')) {
            return $author;
        }

        $parts = explode(' ', $author);

        if (count($parts) < 2) {
            return $author;
        }

        $family = array_pop($parts);

        return $family.', '.implode(' ', $parts);
    }

    /** DOI link first, then the stored PDF link, otherwise nothing. */
    private function paperUrl(Paper $paper): ?string
    {
        if (! empty($paper->doi)) {
            return 'https://doi.org/'.$paper->doi;
        }

        return ! empty($paper->pdf_url) ? $paper->pdf_url : null;
    }

    /** @param  array<int, string>  $authors */
    private function bibtexAuthors(array $authors): ?string
    {
        $clean = array_values(array_filter(
            array_map(fn ($author) => trim(preg_replace('/\s+/u', ' ', (string) $author) ?? ''), $authors),
            fn ($author) => $author !== ''
        ));

        return $clean === [] ? null : implode(' and ', $clean);
    }

    /** Escape braces and backslashes inside a braced BibTeX value. */
    private function bibtexEscape(string $value): string
    {
        return str_replace(['\\', '{', '}'], ['\\\\', '\\{', '\\}'], $value);
    }

    /**
     * Unique citation key: first-author surname + year + first title word,
     * e.g. aminah2024automated. Collisions get a letter suffix (…a, …b).
     *
     * @param  array<string, bool>  $usedKeys
     */
    private function bibtexKey(Paper $paper, array &$usedKeys): string
    {
        $authors = array_values(array_filter(
            array_map(fn ($author) => trim((string) $author), (array) ($paper->authors ?? [])),
            fn ($author) => $author !== ''
        ));

        $surname = '';
        if ($authors !== []) {
            $tokens = explode(' ', preg_replace('/\s+/u', ' ', $authors[0]) ?? '');
            $surname = $this->alnum(strtolower((string) end($tokens)));
        }

        $year = $paper->year !== null ? (string) $paper->year : 'nodate';

        $titleWord = '';
        if (is_string($paper->title) && trim($paper->title) !== '') {
            foreach (preg_split('/\s+/u', trim($paper->title)) ?: [] as $word) {
                $clean = $this->alnum(strtolower((string) $word));
                if (strlen($clean) >= 3) {
                    $titleWord = substr($clean, 0, 15);
                    break;
                }
            }
        }

        $base = ($surname !== '' ? $surname : 'paper').$year.$titleWord;
        $key = $base;
        $suffix = 'a';

        while (isset($usedKeys[$key])) {
            $key = $base.$suffix;
            $suffix++;
        }

        $usedKeys[$key] = true;

        return $key;
    }

    private function alnum(string $value): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);

        return preg_replace('/[^a-z0-9]+/', '', strtolower($ascii !== false ? $ascii : $value)) ?? '';
    }
}
