<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaperAnalysisEvidence extends Model
{
    /** @use HasFactory<\Database\Factories\PaperAnalysisEvidenceFactory> */
    use HasFactory;

    // "evidence" is uncountable in Laravel's pluralizer, so the default
    // table name would be the singular paper_analysis_evidence.
    protected $table = 'paper_analysis_evidences';

    /** @var list<string> */
    protected $fillable = [
        'paper_analysis_id',
        'section',
        'claim',
        'locator',
        'quote',
        'source_field',
    ];

    public function analysis(): BelongsTo
    {
        return $this->belongsTo(PaperAnalysis::class, 'paper_analysis_id');
    }
}
