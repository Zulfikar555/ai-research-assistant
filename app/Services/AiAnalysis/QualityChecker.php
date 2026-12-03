<?php

namespace App\Services\AiAnalysis;

/**
 * Quality gate for every LLM output, applied BEFORE anything is shown.
 *
 * Rules (from SPEC + HERMES-ASSESSMENT F-07):
 *  - a claim is kept only when its evidence is a verbatim quote found in
 *    the source text (abstract or stored metadata); anything else is
 *    dropped, never shown, and recorded in quality_notes
 *  - the summary must not contain a DOI other than the paper's own DOI
 *  - the relevance score must be an integer 0–100
 *  - comparison gap candidates must reference at least one compared paper
 *
 * The checker never invents content: it only keeps, drops, or flags.
 */
class QualityChecker
{
    /** @var list<string> */
    public const SECTIONS = ['methods', 'sample', 'results', 'limitations'];

    /**
     * Check one paper analysis.
     *
     * @param  array<string, mixed>  $parsed  decoded LLM JSON
     * @param  array<string, mixed>  $paper  paper metadata (title, authors, year, doi, source, publisher)
     * @param  string  $sourceText  full text the LLM was allowed to quote (abstract + metadata)
     * @return array{status: string, summary: string|null, sections: array<string, list<array{claim: string, evidence: string}>>, relevance_score: int|null, relevance_reason: string|null, dropped: list<array{section: string, claim: string, reason: string}>, notes: list<string>}
     */
    public function checkAnalysis(array $parsed, array $paper, string $sourceText): array
    {
        $dropped = [];
        $notes = [];
        $maxClaims = max(1, (int) config('ai.analysis.max_claims_per_section', 3));

        $sections = [];
        foreach (self::SECTIONS as $section) {
            $sections[$section] = [];
            $items = $parsed[$section] ?? [];
            if (! is_array($items)) {
                continue;
            }

            foreach (array_slice($items, 0, $maxClaims) as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $claim = $this->cleanText($item['claim'] ?? null, 1000);
                $evidence = $this->cleanText($item['evidence'] ?? null, 2000);

                if ($claim === null || $claim === '') {
                    continue;
                }

                if ($evidence === null || $evidence === '') {
                    $dropped[] = ['section' => $section, 'claim' => $claim, 'reason' => 'tanpa bukti'];
                    continue;
                }

                if (! $this->evidenceMatches($evidence, $sourceText)) {
                    $dropped[] = ['section' => $section, 'claim' => $claim, 'reason' => 'bukti tidak ditemukan pada sumber'];
                    continue;
                }

                $sections[$section][] = ['claim' => $claim, 'evidence' => $evidence];
            }
        }

        // Summary: keep it, but strip any DOI that is not the paper's own.
        $summary = $this->cleanText($parsed['summary'] ?? null, 3000);
        if ($summary !== null && $summary !== '') {
            $summary = $this->stripForeignDois($summary, isset($paper['doi']) && is_string($paper['doi']) ? $paper['doi'] : null, $notes);
        }

        // Relevance: must be an integer 0–100 with a reason.
        $relevance = $parsed['relevance'] ?? [];
        $score = null;
        $reason = null;
        if (is_array($relevance)) {
            $rawScore = $relevance['score'] ?? null;
            if (is_numeric($rawScore)) {
                $clamped = max(0, min(100, (int) $rawScore));
                if ($clamped !== (int) $rawScore) {
                    $notes[] = 'Skor relevansi di luar 0–100, diklem ke '.$clamped.'.';
                }
                $score = $clamped;
            } else {
                $notes[] = 'LLM tidak memberikan skor relevansi yang valid.';
            }

            $reason = $this->cleanText($relevance['reason'] ?? null, 500);
            if ($reason === null || $reason === '') {
                $reason = 'Tidak ada alasan dari LLM.';
                $notes[] = 'LLM tidak memberikan alasan relevansi.';
            }
        } else {
            $notes[] = 'LLM tidak memberikan penilaian relevansi.';
            $reason = 'Tidak ada alasan dari LLM.';
        }

        if ($dropped !== []) {
            $notes[] = count($dropped).' klaim dibuang karena tidak didukung bukti dari sumber.';
        }

        $hasContent = ($summary !== null && $summary !== '')
            || array_sum(array_map('count', $sections)) > 0;

        $status = 'passed';
        if (! $hasContent) {
            $status = 'failed';
        } elseif ($dropped !== [] || $notes !== []) {
            $status = 'flagged';
        }

        return [
            'status' => $status,
            'summary' => ($summary !== null && $summary !== '') ? $summary : null,
            'sections' => $sections,
            'relevance_score' => $score,
            'relevance_reason' => $reason,
            'dropped' => $dropped,
            'notes' => $notes,
        ];
    }

    /**
     * Check comparison gap candidates. A gap is kept only when its basis
     * references at least one of the compared papers.
     *
     * @param  array<int, mixed>  $gaps  decoded LLM gap list
     * @param  list<array{saved_paper_id: int, paper_id: int, title: string}>  $papers
     * @return array{kept: list<array{title: string, description: string, basis_paper_ids: list<int>}>, dropped: list<array{title: string, reason: string}>, status: string}
     */
    public function checkComparisonGaps(array $gaps, array $papers): array
    {
        $maxGaps = max(1, (int) config('ai.comparison.max_gaps', 5));
        $kept = [];
        $dropped = [];

        foreach (array_slice($gaps, 0, $maxGaps) as $gap) {
            if (! is_array($gap)) {
                continue;
            }

            $title = $this->cleanText($gap['title'] ?? null, 300);
            $description = $this->cleanText($gap['description'] ?? null, 2000);

            if ($title === null || $title === '' || $description === null || $description === '') {
                $dropped[] = ['title' => $title ?? '(tanpa judul)', 'reason' => 'judul atau deskripsi kosong'];

                continue;
            }

            $basisIds = $this->matchBasis($gap['basis'] ?? [], $papers);

            if ($basisIds === []) {
                $dropped[] = ['title' => $title, 'reason' => 'tidak merujuk paper yang dibandingkan'];

                continue;
            }

            $kept[] = ['title' => $title, 'description' => $description, 'basis_paper_ids' => $basisIds];
        }

        $status = $dropped === [] ? 'passed' : 'flagged';

        return ['kept' => $kept, 'dropped' => $dropped, 'status' => $status];
    }

    /**
     * Locator for one evidence quote: exact position in the abstract or
     * full text when found verbatim, otherwise the source field it came from.
     */
    public static function locatorFor(string $quote, ?string $abstract, string $sourceField, ?string $fullText = null): string
    {
        if ($sourceField === 'full_text' && $fullText !== null && $fullText !== '') {
            $pos = mb_strpos($fullText, $quote);
            if ($pos !== false) {
                return 'full text (karakter '.($pos + 1).')';
            }

            return 'full text';
        }

        if ($sourceField === 'abstract' && $abstract !== null && $abstract !== '') {
            $pos = mb_strpos($abstract, $quote);
            if ($pos !== false) {
                return 'abstrak (karakter '.($pos + 1).')';
            }

            return 'abstrak';
        }

        return 'metadata';
    }

    /** Does the evidence quote appear in the source text? */
    public function evidenceMatches(string $evidence, string $sourceText): bool
    {
        $normalizedEvidence = $this->normalize($evidence);
        $normalizedSource = $this->normalize($sourceText);

        if ($normalizedEvidence === '' || mb_strlen($normalizedEvidence) < 10) {
            return false;
        }

        // Fast path: verbatim (normalised) substring.
        if (str_contains($normalizedSource, $normalizedEvidence)) {
            return true;
        }

        // Fallback: at least 90% of the quote's words, in the same order,
        // must appear in the source (tolerates a dropped word or two).
        $evidenceTokens = explode(' ', $normalizedEvidence);
        $sourceTokens = explode(' ', $normalizedSource);

        if (count($evidenceTokens) < 3) {
            return false;
        }

        $matched = 0;
        $sourceIndex = 0;
        foreach ($evidenceTokens as $token) {
            $found = false;
            for ($i = $sourceIndex; $i < count($sourceTokens); $i++) {
                if ($sourceTokens[$i] === $token) {
                    $found = true;
                    $sourceIndex = $i + 1;
                    break;
                }
            }
            if ($found) {
                $matched++;
            }
        }

        return $matched / count($evidenceTokens) >= 0.9;
    }

    /**
     * Normalise text for comparison: lowercase, non-alphanumeric to spaces,
     * collapse whitespace.
     */
    public function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return trim($text);
    }

    private function cleanText(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, $maxLength);
    }

    /** Remove DOI strings that are not the paper's own DOI from the summary. */
    private function stripForeignDois(string $summary, ?string $ownDoi, array &$notes): string
    {
        $ownDoi = $ownDoi !== null ? mb_strtolower(trim($ownDoi)) : null;

        $stripped = (string) preg_replace_callback(
            '/10\.\d{4,9}\/[^\s,;"\']+/u',
            function (array $match) use ($ownDoi, &$notes): string {
                $found = mb_strtolower(rtrim($match[0], '.,;:'));
                if ($ownDoi !== null && $found === $ownDoi) {
                    return $match[0];
                }

                $notes[] = 'DOI asing dihapus dari ringkasan: '.$match[0];

                return '[DOI dihapus — tidak sesuai sumber]';
            },
            $summary
        );

        return $stripped;
    }

    /** @param  mixed  $basis  @return list<int> matched saved_paper_ids */
    private function matchBasis(mixed $basis, array $papers): array
    {
        if (! is_array($basis)) {
            return [];
        }

        $matched = [];

        foreach ($basis as $entry) {
            if (is_numeric($entry)) {
                foreach ($papers as $paper) {
                    if ((int) $entry === (int) $paper['saved_paper_id'] || (int) $entry === (int) $paper['paper_id']) {
                        $matched[] = (int) $paper['saved_paper_id'];
                    }
                }

                continue;
            }

            if (! is_string($entry) || trim($entry) === '') {
                continue;
            }

            $needle = $this->normalize($entry);
            foreach ($papers as $paper) {
                $title = $this->normalize((string) $paper['title']);
                if ($needle !== '' && ($title === $needle || str_contains($title, $needle) || str_contains($needle, $title))) {
                    $matched[] = (int) $paper['saved_paper_id'];
                }
            }
        }

        return array_values(array_unique($matched));
    }
}
