<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResearchComparison extends Model
{
    /** @use HasFactory<\Database\Factories\ResearchComparisonFactory> */
    use HasFactory;

    public const STATUSES = ['queued', 'running', 'done', 'failed'];

    public const QUALITY_STATUSES = ['pending', 'passed', 'flagged', 'failed'];

    /** @var list<string> */
    protected $fillable = [
        'project_id',
        'saved_paper_ids',
        'status',
        'summary',
        'comparison_table',
        'gap_candidates',
        'quality_status',
        'quality_notes',
        'error_message',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'saved_paper_ids' => 'array',
            'comparison_table' => 'array',
            'gap_candidates' => 'array',
            'quality_notes' => 'array',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(ResearchProject::class);
    }

    /** @return list<int> */
    public function paperIds(): array
    {
        return array_values(array_map('intval', (array) ($this->saved_paper_ids ?? [])));
    }
}
