<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaperAnalysis extends Model
{
    /** @use HasFactory<\Database\Factories\PaperAnalysisFactory> */
    use HasFactory;

    public const SCOPES = ['metadata', 'abstract', 'full_text'];

    public const STATUSES = ['queued', 'running', 'done', 'failed'];

    public const SECTIONS = ['methods', 'sample', 'results', 'limitations'];

    public const QUALITY_STATUSES = ['pending', 'passed', 'flagged', 'failed'];

    /** @var list<string> */
    protected $fillable = [
        'saved_paper_id',
        'requested_via',
        'notify_chat_id',
        'input_scope',
        'status',
        'summary',
        'methods',
        'sample',
        'results',
        'limitations',
        'relevance_score',
        'relevance_reason',
        'quality_status',
        'quality_notes',
        'error_message',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'methods' => 'array',
            'sample' => 'array',
            'results' => 'array',
            'limitations' => 'array',
            'relevance_score' => 'integer',
            'quality_notes' => 'array',
        ];
    }

    public function savedPaper(): BelongsTo
    {
        return $this->belongsTo(SavedPaper::class);
    }

    public function evidences(): HasMany
    {
        return $this->hasMany(PaperAnalysisEvidence::class);
    }

    /** The owning project, reached through the saved paper. */
    public function project(): ResearchProject
    {
        return $this->savedPaper->project;
    }

    /** Claims of one section (each item: {claim, evidence}), empty when none. */
    public function sectionClaims(string $section): array
    {
        $value = $this->getAttribute($section);

        return is_array($value) ? $value : [];
    }
}
