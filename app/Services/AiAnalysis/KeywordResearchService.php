<?php

namespace App\Services\AiAnalysis;

use App\Models\KeywordSet;
use App\Models\ResearchProject;
use App\Services\AiAnalysis\Exceptions\LlmUnavailableException;

/**
 * Keyword Researcher (Fase 7).
 *
 * Generates search-term variations for one research project from its
 * title + description, in Bahasa Indonesia and English: synonyms, related
 * terms, and acronym expansions. Keywords are search terms only — the
 * prompt forbids paper titles, DOIs, and author names, and nothing here
 * invents papers. Output is cleaned (trimmed, deduplicated, capped) and
 * stored on the KeywordSet row; an empty result is a clear failure, not
 * a silent empty set.
 */
class KeywordResearchService
{
    public function __construct(
        private readonly LlmClient $llm,
    ) {}

    /**
     * Generate keywords for one keyword set and persist the result (or a
     * clear failed status). Throws only for LLM transport problems
     * (LlmUnavailableException / LlmRateLimitedException).
     */
    public function generate(KeywordSet $set): void
    {
        $project = $set->project;

        $raw = $this->llm->chat($this->messages($project), ['max_tokens' => 1500]);

        $parsed = LlmJsonParser::extractObject($raw);
        if ($parsed === null) {
            throw new LlmUnavailableException('LLM mengembalikan jawaban yang tidak dapat dibaca, coba lagi nanti.');
        }

        $keywordsId = $this->cleanKeywords($parsed['keywords_id'] ?? $parsed['indonesian'] ?? []);
        $keywordsEn = $this->cleanKeywords($parsed['keywords_en'] ?? $parsed['english'] ?? []);

        if ($keywordsId === [] && $keywordsEn === []) {
            $set->update([
                'status' => 'failed',
                'error_message' => 'LLM tidak menghasilkan kata kunci yang dapat dipakai.',
            ]);

            return;
        }

        $set->update([
            'status' => 'done',
            'keywords_id' => $keywordsId === [] ? null : $keywordsId,
            'keywords_en' => $keywordsEn === [] ? null : $keywordsEn,
            'error_message' => null,
        ]);
    }

    /** @return list<array{role: string, content: string}> */
    private function messages(ResearchProject $project): array
    {
        $max = max(1, (int) config('ai.keywords.max_per_locale', 12));

        $system = 'Kamu adalah asisten riset akademik. Jawab HANYA dengan satu objek JSON valid, tanpa teks lain. '
            .'Buat variasi kata kunci pencarian yang SPESIFIK untuk topik yang diberikan: sinonim, istilah terkait, '
            .'dan perluasan akronim. Jangan pernah menulis judul paper, DOI, nama penulis, atau sitasi — hanya istilah pencarian. '
            .'Setiap kata kunci berupa frasa pendek (maksimal 5 kata).';

        $user = <<<PROMPT
            Topik proyek riset: {$project->title}
            Deskripsi proyek: {$project->description}

            Buat variasi kata kunci pencarian untuk topik di atas dan kembalikan JSON dengan skema persis ini (maksimal {$max} kata kunci per bahasa):
            {
              "keywords_id": ["kata kunci Bahasa Indonesia", "..."],
              "keywords_en": ["English keyword", "..."]
            }
            Kata kunci harus benar-benar terkait topik (sinonim, istilah sepadan, akronim beserta kepanjangannya).
            PROMPT;

        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ];
    }

    /** @return list<string> trimmed, deduplicated (case-insensitive), capped */
    private function cleanKeywords(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $max = max(1, (int) config('ai.keywords.max_per_locale', 12));
        $maxLength = max(10, (int) config('ai.keywords.max_keyword_length', 100));

        $seen = [];
        $out = [];

        foreach ($value as $item) {
            if (! is_string($item)) {
                continue;
            }

            $keyword = trim((string) preg_replace('/\s+/u', ' ', $item));
            if ($keyword === '' || mb_strlen($keyword) > $maxLength) {
                continue;
            }

            $key = mb_strtolower($keyword);
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $out[] = $keyword;

            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }
}
