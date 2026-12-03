<?php

namespace App\Http\Requests;

use App\Services\AcademicSearch\AcademicSearchService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class JournalSearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $maxYear = (int) date('Y') + 1;

        return [
            'query' => ['required', 'string', 'min:2', 'max:300'],
            'year_from' => ['nullable', 'integer', 'min:1800', 'max:'.$maxYear],
            'year_to' => ['nullable', 'integer', 'min:1800', 'max:'.$maxYear, 'gte:year_from'],
            'author' => ['nullable', 'string', 'max:150'],
            'doi' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', 'string', 'max:100'],
            'source' => ['nullable', 'string', 'max:150'],
            'sources' => ['sometimes', 'array', 'max:3'],
            'sources.*' => ['string', Rule::in(AcademicSearchService::providerKeys())],
        ];
    }

    /** @return array<string, mixed> */
    public function criteria(): array
    {
        $data = $this->validated();

        return [
            'query' => trim((string) $data['query']),
            'year_from' => isset($data['year_from']) ? (int) $data['year_from'] : null,
            'year_to' => isset($data['year_to']) ? (int) $data['year_to'] : null,
            'author' => $this->filled('author') ? trim((string) $data['author']) : null,
            'doi' => $this->filled('doi') ? trim((string) $data['doi']) : null,
            'type' => $this->filled('type') ? trim((string) $data['type']) : null,
            'source' => $this->filled('source') ? trim((string) $data['source']) : null,
            'sources' => array_values(array_unique((array) ($data['sources'] ?? []))),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'query.required' => 'Masukkan topik, judul, atau kata kunci pencarian.',
            'query.min' => 'Kata kunci minimal 2 karakter.',
            'year_to.gte' => 'Tahun akhir tidak boleh lebih kecil dari tahun awal.',
            'sources.*.in' => 'Sumber akademik tidak dikenal.',
        ];
    }
}
