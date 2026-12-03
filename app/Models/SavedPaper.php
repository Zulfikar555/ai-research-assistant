<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SavedPaper extends Model
{
    /** @use HasFactory<\Database\Factories\SavedPaperFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'project_id',
        'paper_id',
        'notes',
        'mendeley_document_id',
        'pdf_status',
        'mendeley_file_id',
        'pdf_filehash',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(ResearchProject::class, 'project_id');
    }

    public function paper(): BelongsTo
    {
        return $this->belongsTo(Paper::class);
    }

    /** All AI analyses of this saved paper, newest first. */
    public function analyses(): HasMany
    {
        return $this->hasMany(PaperAnalysis::class)->latest();
    }

    /** The most recent AI analysis, if any. */
    public function latestAnalysis(): HasOne
    {
        return $this->hasOne(PaperAnalysis::class)->latestOfMany();
    }
}
