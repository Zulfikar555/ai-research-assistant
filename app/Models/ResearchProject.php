<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class ResearchProject extends Model
{
    public const STATUSES = ['active', 'archived'];

    /** @use HasFactory<\Database\Factories\ResearchProjectFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'title',
        'description',
        'status',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function savedPapers(): HasMany
    {
        return $this->hasMany(SavedPaper::class, 'project_id');
    }

    /** Generated keyword sets, newest first. */
    public function keywordSets(): HasMany
    {
        return $this->hasMany(KeywordSet::class, 'project_id')->latest();
    }

    public function exportHistories(): HasMany
    {
        return $this->hasMany(ExportHistory::class, 'project_id');
    }

    public function comparisons(): HasMany
    {
        return $this->hasMany(ResearchComparison::class, 'project_id');
    }

    /** AI analyses of all saved papers in this project. */
    public function analyses(): HasManyThrough
    {
        return $this->hasManyThrough(PaperAnalysis::class, SavedPaper::class, 'project_id', 'saved_paper_id');
    }

    public function papers(): BelongsToMany
    {
        return $this->belongsToMany(Paper::class, 'saved_papers', 'project_id', 'paper_id')
            ->withPivot('id', 'notes')
            ->withTimestamps();
    }
}
