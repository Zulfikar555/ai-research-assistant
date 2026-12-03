<?php

namespace App\Services\Mendeley;

/** Boundary to the Mendeley API. Implementations never throw for API failures. */
interface MendeleyClientInterface
{
    public function profile(): MendeleyResult;

    /** @return MendeleyResult with data = list of raw Mendeley documents */
    public function listDocuments(int $limit = 100): MendeleyResult;

    /** @return MendeleyResult with data = one raw Mendeley document */
    public function getDocument(string $id): MendeleyResult;

    /**
     * @param  array{title: string, type?: string, doi?: string|null}  $payload
     * @return MendeleyResult with data = the created Mendeley document
     */
    public function addDocument(array $payload): MendeleyResult;

    public function deleteDocument(string $id): MendeleyResult;

    /** @return MendeleyResult with data = list of raw Mendeley files for the document */
    public function listFiles(string $documentId): MendeleyResult;

    /**
     * Upload raw PDF bytes as a file attached to the document.
     *
     * @return MendeleyResult with data = the created Mendeley file object
     */
    public function uploadFile(string $documentId, string $path, string $filename): MendeleyResult;
}
