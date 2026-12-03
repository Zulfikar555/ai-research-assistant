<?php

namespace App\Contracts;

interface AcademicSearchProvider
{
    /** Stable provider key used in URLs, config and UI. */
    public function key(): string;

    /** Human readable provider name. */
    public function label(): string;

    /**
     * Search the provider and return normalised paper arrays.
     *
     * @param  array<string, mixed>  $criteria
     * @return list<array<string, mixed>>
     */
    public function search(array $criteria): array;

    /**
     * Fetch the full record for one provider specific identifier.
     *
     * @return array<string, mixed>|null null when the provider does not know the id
     */
    public function article(string $id): ?array;
}
