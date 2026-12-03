<?php

namespace Tests\Support;

use App\Models\Paper;
use App\Services\AcademicSearch\AcademicApiClient;
use App\Services\AiAnalysis\FullTextService;
use App\Services\AiAnalysis\PdfTextExtractor;

/**
 * Scriptable FullTextService for uploadPdf tests: records the temp
 * path it was given and writes stub PDF bytes on success, so the
 * tests can assert the temp file is deleted afterwards.
 */
class StubFullTextService extends FullTextService
{
    public ?string $lastDownloadPath = null;

    public int $downloadCalls = 0;

    /** @var array{source?: string, url?: string, error?: string, unavailable?: bool} */
    public array $downloadResult = ['source' => 'provider', 'url' => 'https://example.org/paper.pdf'];

    public function __construct()
    {
        parent::__construct(new AcademicApiClient, new PdfTextExtractor);
    }

    public function download(Paper $paper, string $path): array
    {
        $this->downloadCalls++;
        $this->lastDownloadPath = $path;

        if (! isset($this->downloadResult['error'])) {
            file_put_contents($path, '%PDF-1.4 stub bytes');
        }

        return $this->downloadResult;
    }
}
