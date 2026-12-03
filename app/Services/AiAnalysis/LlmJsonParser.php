<?php

namespace App\Services\AiAnalysis;

/**
 * Extracts the first JSON object from an LLM reply. Models often wrap the
 * JSON in ```json fences or add a short preamble, so the raw reply is
 * rarely parseable as-is.
 */
class LlmJsonParser
{
    /** @return array<string, mixed>|null decoded object, or null when no valid JSON object is found */
    public static function extractObject(string $text): ?array
    {
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        // Strip a surrounding markdown code fence if present.
        if (str_starts_with($text, '```')) {
            $text = (string) preg_replace('/^```(?:json)?\s*/i', '', $text);
            $text = (string) preg_replace('/\s*```\s*$/', '', $text);
            $text = trim($text);
        }

        $start = mb_strpos($text, '{');
        $end = mb_strrpos($text, '}');

        if ($start === false || $end === false || $end <= $start) {
            return null;
        }

        $decoded = json_decode(mb_substr($text, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : null;
    }
}
