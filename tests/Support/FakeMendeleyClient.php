<?php

namespace Tests\Support;

use App\Services\Mendeley\MendeleyClientInterface;
use App\Services\Mendeley\MendeleyResult;

/** Scripted fake for the Mendeley API boundary. Records every call. */
class FakeMendeleyClient implements MendeleyClientInterface
{
    /** @var list<array{method: string, args: mixed}> */
    public array $calls = [];

    /** @param  array<string, mixed>|null  $profile */
    public function __construct(
        public ?array $profile = ['id' => 'mendeley-user-1', 'display_name' => 'Test User', 'email' => 'test@example.org'],
        /** @var list<array<string, mixed>> */
        public array $documents = [],
        /** @var array<string, mixed>|null */
        public ?array $addDocument = ['id' => 'mendeley-doc-1'],
        public ?MendeleyResult $profileError = null,
        public ?MendeleyResult $listError = null,
        public ?MendeleyResult $addError = null,
        public ?MendeleyResult $deleteError = null,
        /** @var list<array<string, mixed>> files returned by listFiles */
        public array $files = [],
        /** @var array<string, mixed>|null file object returned by uploadFile */
        public ?array $uploadFile = ['id' => 'mendeley-file-1', 'size' => 1234, 'filehash' => 'abc123'],
        public ?MendeleyResult $listFilesError = null,
        public ?MendeleyResult $uploadError = null,
    ) {}

    public function profile(): MendeleyResult
    {
        $this->calls[] = ['method' => 'profile', 'args' => null];

        return $this->profileError ?? MendeleyResult::success(200, $this->profile);
    }

    public function listDocuments(int $limit = 100): MendeleyResult
    {
        $this->calls[] = ['method' => 'listDocuments', 'args' => $limit];

        return $this->listError ?? MendeleyResult::success(200, array_slice($this->documents, 0, $limit));
    }

    public function getDocument(string $id): MendeleyResult
    {
        $this->calls[] = ['method' => 'getDocument', 'args' => $id];

        foreach ($this->documents as $document) {
            if (($document['id'] ?? null) === $id) {
                return MendeleyResult::success(200, $document);
            }
        }

        return MendeleyResult::failure(404, 'Dokumen tidak ditemukan di Mendeley.');
    }

    public function addDocument(array $payload): MendeleyResult
    {
        $this->calls[] = ['method' => 'addDocument', 'args' => $payload];

        return $this->addError ?? MendeleyResult::success(201, $this->addDocument);
    }

    public function deleteDocument(string $id): MendeleyResult
    {
        $this->calls[] = ['method' => 'deleteDocument', 'args' => $id];

        return $this->deleteError ?? MendeleyResult::success(200, ['deleted' => true, 'id' => $id]);
    }

    public function listFiles(string $documentId): MendeleyResult
    {
        $this->calls[] = ['method' => 'listFiles', 'args' => $documentId];

        return $this->listFilesError ?? MendeleyResult::success(200, $this->files);
    }

    public function uploadFile(string $documentId, string $path, string $filename): MendeleyResult
    {
        $this->calls[] = ['method' => 'uploadFile', 'args' => [
            'document_id' => $documentId,
            'path' => $path,
            'filename' => $filename,
        ]];

        return $this->uploadError ?? MendeleyResult::success(201, $this->uploadFile);
    }

    public function callsTo(string $method): int
    {
        return count(array_filter($this->calls, fn ($call) => $call['method'] === $method));
    }
}
