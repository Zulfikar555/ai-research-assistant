<?php

namespace App\Services\AiAnalysis;

use Symfony\Component\Process\Process;

/**
 * Extracts plain text from a PDF file with pdftotext (poppler-utils).
 *
 * The binary path is configurable (ai.full_text.pdftotext_binary); a
 * missing binary is a clear RuntimeException, never a silent empty
 * result. Output is normalised whitespace, capped by the caller.
 */
class PdfTextExtractor
{
    /** Extract text from a PDF file into $txtPath, return the text or null. */
    public function extract(string $pdfPath, string $txtPath): ?string
    {
        $binary = (string) config('ai.full_text.pdftotext_binary', 'pdftotext');

        if (! is_file($pdfPath)) {
            return null;
        }

        $process = new Process([$binary, '-layout', $pdfPath, $txtPath]);
        $process->setTimeout(max(10, (int) config('ai.full_text.extract_timeout', 60)));

        try {
            $process->run();
        } catch (\Throwable) {
            return null;
        }

        if (! $process->isSuccessful() || ! is_file($txtPath)) {
            return null;
        }

        $text = file_get_contents($txtPath);
        if ($text === false) {
            return null;
        }

        $text = $this->normalize($text);

        return $text === '' ? null : $text;
    }

    /** Is the configured pdftotext binary callable? */
    public function available(): bool
    {
        $binary = (string) config('ai.full_text.pdftotext_binary', 'pdftotext');

        if (str_contains($binary, '/')) {
            return is_executable($binary);
        }

        $found = trim((string) shell_exec('command -v '.escapeshellarg($binary).' 2>/dev/null'));

        return $found !== '';
    }

    private function normalize(string $text): string
    {
        // pdftotext -layout pads columns with spaces and form feeds.
        $text = str_replace(["\f", "\r"], "\n", $text);
        $text = (string) preg_replace('/[ \t]+/u', ' ', $text);
        $text = (string) preg_replace('/\n{3,}/u', "\n\n", $text);

        return trim($text);
    }
}
