<?php

namespace App\Models;

use App\Services\AcademicSearch\PaperNormalizer;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Paper extends Model
{
    /** @use HasFactory<\Database\Factories\PaperFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'doi',
        'title_key',
        'title',
        'authors',
        'year',
        'publisher',
        'source',
        'abstract',
        'pdf_url',
        'pdf_status',
        'open_access',
        'provider',
        'provider_id',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'authors' => 'array',
            'year' => 'integer',
            'open_access' => 'boolean',
        ];
    }

    public function savedPapers(): HasMany
    {
        return $this->hasMany(SavedPaper::class);
    }

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(ResearchProject::class, 'saved_papers', 'paper_id', 'project_id')
            ->withPivot('id', 'notes')
            ->withTimestamps();
    }

    /**
     * Find the stored paper for a normalised provider result, or create it.
     * Identity is the DOI when present, otherwise the normalised title + year.
     * Existing rows are only enriched with fields that are still empty — the
     * stored record is never overwritten with thinner metadata.
     *
     * @param  array<string, mixed>  $paper  normalised provider result
     */
    public static function findOrCreateFromNormalized(array $paper): self
    {
        $doi = PaperNormalizer::doi($paper['doi'] ?? null);
        $titleKey = PaperNormalizer::titleKey($paper['title'] ?? null);

        $existing = null;
        if ($doi !== null) {
            $existing = static::where('doi', $doi)->first();
        } elseif ($titleKey !== null) {
            $existing = static::where('title_key', $titleKey)
                ->get()
                ->first(fn (self $candidate) => $candidate->year === (isset($paper['year']) && is_numeric($paper['year']) ? (int) $paper['year'] : null));
        }

        if ($existing !== null) {
            $existing->fillMissingFromNormalized($paper);
            $existing->save();

            return $existing;
        }

        return static::create(static::attributesFromNormalized($paper));
    }

    /** @param  array<string, mixed>  $paper */
    public static function attributesFromNormalized(array $paper): array
    {
        return [
            'doi' => PaperNormalizer::doi($paper['doi'] ?? null),
            'title_key' => PaperNormalizer::titleKey($paper['title'] ?? null),
            'title' => (string) ($paper['title'] ?? ''),
            'authors' => array_values((array) ($paper['authors'] ?? [])),
            'year' => isset($paper['year']) && is_numeric($paper['year']) ? (int) $paper['year'] : null,
            'publisher' => isset($paper['publisher']) && is_string($paper['publisher']) ? $paper['publisher'] : null,
            'source' => isset($paper['source']) && is_string($paper['source']) ? $paper['source'] : null,
            'abstract' => isset($paper['abstract']) && is_string($paper['abstract']) ? $paper['abstract'] : null,
            'pdf_url' => isset($paper['pdf_url']) && is_string($paper['pdf_url']) ? $paper['pdf_url'] : null,
            'pdf_status' => in_array($paper['pdf_status'] ?? null, ['available', 'limited', 'unavailable'], true)
                ? $paper['pdf_status']
                : 'unavailable',
            'open_access' => ! empty($paper['open_access']),
            'provider' => isset($paper['provider']) && is_string($paper['provider']) ? $paper['provider'] : null,
            'provider_id' => isset($paper['provider_id']) && is_string($paper['provider_id']) ? $paper['provider_id'] : null,
        ];
    }

    /** Fill only fields that are still empty on this row. */
    public function fillMissingFromNormalized(array $paper): void
    {
        foreach (static::attributesFromNormalized($paper) as $key => $value) {
            if ($key === 'doi' || $key === 'title_key') {
                continue;
            }

            $current = $this->getAttribute($key);

            if (($current === null || $current === '' || $current === []) && $value !== null && $value !== '' && $value !== []) {
                $this->setAttribute($key, $value);
            }
        }

        // A PDF link found later still upgrades the status.
        if (($this->pdf_status ?? 'unavailable') !== 'available' && ! empty($paper['pdf_url'])) {
            $this->pdf_status = 'available';
            $this->pdf_url = (string) $paper['pdf_url'];
        }
    }

    /** @return array<string, mixed> normalised shape, for validation and display */
    public function toNormalizedArray(): array
    {
        return [
            'provider' => $this->provider,
            'provider_id' => $this->provider_id,
            'title' => $this->title,
            'authors' => $this->authors ?? [],
            'year' => $this->year,
            'doi' => $this->doi,
            'type' => null,
            'source' => $this->source,
            'publisher' => $this->publisher,
            'abstract' => $this->abstract,
            'url' => $this->doi !== null ? 'https://doi.org/'.$this->doi : null,
            'pdf_url' => $this->pdf_url,
            'pdf_status' => $this->pdf_status,
            'open_access' => (bool) $this->open_access,
        ];
    }
}
