<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KeywordSet extends Model
{
    /** @use HasFactory<\Database\Factories\KeywordSetFactory> */
    use HasFactory;

    public const STATUSES = ['queued', 'running', 'done', 'failed'];

    /** @var list<string> */
    protected $fillable = [
        'project_id',
        'status',
        'keywords_id',
        'keywords_en',
        'error_message',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'keywords_id' => 'array',
            'keywords_en' => 'array',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(ResearchProject::class);
    }

    /** @return list<string> */
    public function keywordsId(): array
    {
        return array_values(array_filter((array) ($this->keywords_id ?? []), 'is_string'));
    }

    /** @return list<string> */
    public function keywordsEn(): array
    {
        return array_values(array_filter((array) ($this->keywords_en ?? []), 'is_string'));
    }
}
